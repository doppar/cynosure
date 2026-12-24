<?php

namespace Doppar\Cynosure;

use Doppar\Authorizer\Authorizer;
use Doppar\Cynosure\Alerts\AlertChecker;
use Doppar\Cynosure\Alerts\Announcer;
use Doppar\Cynosure\Alerts\Webhook;
use Doppar\Cynosure\Console\CheckCommand;
use Doppar\Cynosure\Console\PruneCommand;
use Doppar\Cynosure\Http\ActionController;
use Doppar\Cynosure\Http\DataController;
use Doppar\Cynosure\Http\PageController;
use Doppar\Cynosure\Recording\Recorder;
use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Support\Access;
use Doppar\Cynosure\Support\Monitor;
use Doppar\Cynosure\Support\Settings;
use Doppar\Cynosure\Support\ShortCache;
use Doppar\Cynosure\Support\Throughput;
use Doppar\Queue\QueueManager;
use Doppar\Queue\Signals\JobFailed;
use Doppar\Queue\Signals\JobLeaseLost;
use Doppar\Queue\Signals\JobProcessed;
use Doppar\Queue\Signals\JobReleased;
use Doppar\Queue\Signals\JobStarted;
use Doppar\Queue\Signals\WorkerHeartbeat;
use Doppar\Queue\Signals\WorkerStopped;
use Phaseolies\Launchers\ServiceLauncher;
use Phaseolies\Signals\Contracts\SignalBusInterface;
use Phaseolies\Support\Facades\Log;
use Phaseolies\Support\Facades\Mail;
use Phaseolies\Support\Facades\Signal;
use Phaseolies\Support\Mail\Mailable;

class CynosureLauncher extends ServiceLauncher
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfig(__DIR__ . '/../config/cynosure.php', 'cynosure');

        $clock = static fn(): int => time();
        $report = static function (string $message): void {
            Log::error($message);
        };

        $this->app->singleton(Settings::class, static fn(): Settings => Settings::fromConfig());
        $this->app->singleton(ShortCache::class, static fn(): ShortCache => new ShortCache(app('cache')));

        $this->app->singleton(Store::class, static fn(): Store => new Store(
            app(Settings::class)->get('database')
        ));

        $this->app->bind(Access::class, static fn(): Access => new Access(
            self::guard(),
            app(Settings::class)
        ));

        $this->app->singleton(Recorder::class, static fn(): Recorder => new Recorder(
            app(Store::class),
            (int) app(Settings::class)->get('history.per_minute', 60),
            $clock,
            $report
        ));

        $this->app->singleton(Monitor::class, static fn(): Monitor => new Monitor(
            app(QueueManager::class),
            app(Store::class),
            app(Settings::class),
            $clock
        ));

        $this->app->singleton(Throughput::class, static fn(): Throughput => new Throughput(app(Store::class), $clock));

        $this->app->singleton(AlertChecker::class, static fn(): AlertChecker => new AlertChecker(
            app(Monitor::class),
            app(Store::class),
            app(Settings::class),
            $clock,
            new Announcer(
                app(Settings::class),
                app(SignalBusInterface::class),
                static function (string $to, Mailable $mail): void {
                    Mail::to($to)->send($mail);
                },
                (new Webhook())->send(...),
                $report
            )
        ));
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function launch(): void
    {
        $this->loadMigrations(__DIR__ . '/../database/migrations');
        $this->loadViews(__DIR__ . '/../resources/views', 'cynosure');

        $this->publishes([
            __DIR__ . '/../database/migrations' => schema_path('migrations'),
        ], 'migrations');

        $this->publishes([
            __DIR__ . '/../config/cynosure.php' => config_path('cynosure.php'),
        ], 'config');

        $this->commands([
            CheckCommand::class,
            PruneCommand::class,
        ]);

        if (!config('cynosure.enabled', true)) {
            return;
        }

        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->recordJobs();
        }
    }

    /**
     * Get Guard from the container
     *
     * @return Authorizer
     */
    private static function guard(): Authorizer
    {
        return app('authorizer.guard');
    }

    /**
     * Register the routes of the dashboard
     *
     * @return void
     */
    private function registerRoutes(): void
    {
        $path = '/' . Settings::fromConfig()->path();
        $middleware = array_values((array) config('cynosure.middleware', []));

        $routes = [
            ['get', '', [PageController::class, 'show']],
            ['get', '/assets/{file}', [PageController::class, 'asset']],
            ['get', '/data/state', [DataController::class, 'state']],
            ['get', '/data/throughput', [DataController::class, 'throughput']],
            ['get', '/data/jobs', [DataController::class, 'jobs']],
            ['get', '/data/failed', [DataController::class, 'failed']],
            ['get', '/data/failed-job', [DataController::class, 'failedJob']],
            ['get', '/data/alerts', [DataController::class, 'alerts']],
            ['post', '/actions/pause', [ActionController::class, 'pause']],
            ['post', '/actions/resume', [ActionController::class, 'resume']],
            ['post', '/actions/clear', [ActionController::class, 'clear']],
            ['post', '/actions/restart', [ActionController::class, 'restart']],
            ['post', '/actions/retry', [ActionController::class, 'retry']],
            ['post', '/actions/delete', [ActionController::class, 'forget']],
            ['post', '/actions/retry-many', [ActionController::class, 'retryMany']],
            ['post', '/actions/delete-many', [ActionController::class, 'forgetMany']],
        ];

        foreach (PageController::PAGES as $page) {
            $routes[] = ['get', "/{$page}", [PageController::class, 'show']];
        }

        foreach ($routes as [$method, $uri, $action]) {
            $route = $this->app['route']->{$method}($path . $uri, $action);

            if ($middleware !== []) {
                $route->middleware($middleware);
            }
        }
    }

    /**
     * Record what the workers of this process do
     *
     * @return void
     */
    private function recordJobs(): void
    {
        Signal::on(JobStarted::class, static fn(JobStarted $signal) => app(Recorder::class)->started($signal));
        Signal::on(JobProcessed::class, static fn(JobProcessed $signal) => app(Recorder::class)->processed($signal));
        Signal::on(JobReleased::class, static fn(JobReleased $signal) => app(Recorder::class)->released($signal));
        Signal::on(JobFailed::class, static fn(JobFailed $signal) => app(Recorder::class)->failed($signal));
        Signal::on(JobLeaseLost::class, static fn(JobLeaseLost $signal) => app(Recorder::class)->lost($signal));
        Signal::on(WorkerHeartbeat::class, static fn(WorkerHeartbeat $signal) => app(Recorder::class)->flushWhenDue());
        Signal::on(WorkerStopped::class, static fn(WorkerStopped $signal) => app(Recorder::class)->flush());
    }
}
