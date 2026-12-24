<?php

namespace Doppar\Cynosure\Tests\Unit;

use Doppar\Cynosure\Alerts\AlertChecker;
use Doppar\Cynosure\Alerts\AlertMail;
use Doppar\Cynosure\Alerts\Announcer;
use Doppar\Cynosure\Alerts\Problem;
use Doppar\Cynosure\Recording\Tally;
use Doppar\Cynosure\Signals\AlertRaised;
use Doppar\Cynosure\Signals\AlertResolved;
use Doppar\Cynosure\Support\Monitor;
use Doppar\Cynosure\Support\Settings;
use Doppar\Cynosure\Tests\Support\FlakyJob;
use Doppar\Cynosure\Tests\TestCase;
use Doppar\Queue\QueueManager;

class AlertsTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private array $mails = [];

    /**
     * @var array<int, string>
     */
    private array $posts = [];

    private bool $mailWorks = true;

    private QueueManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure('cynosure', ['alerts' => ['mail' => ['ops@example.com']]]);
        $this->configure('app', ['name' => 'Shop', 'url' => 'https://shop.test/']);
        $this->manager = $this->queue();
        $this->listen(AlertRaised::class, AlertResolved::class);
    }

    /**
     * @return array{open: array<int, Problem>, raised: int, resolved: int}
     */
    private function check(): array
    {
        $settings = Settings::fromConfig();
        $send = function (string $to, AlertMail $mail): void {
            if (!$this->mailWorks) {
                throw new \RuntimeException('SMTP is down');
            }

            $this->mails[] = (string) (new \ReflectionProperty($mail, 'subject'))->getValue($mail);
        };

        return (new AlertChecker(
            new Monitor($this->manager, $this->store(), $settings, $this->clock()),
            $this->store(),
            $settings,
            $this->clock(),
            new Announcer($settings, $this->bus, $send, function (string $url, string $title): void {
                $this->posts[] = "{$url} {$title}";
            }, static function (): void {})
        ))->check();
    }

    public function testAProblemIsAnnouncedOnceRemindedAndSolved(): void
    {
        $this->manager->push(new FlakyJob());
        $this->assertSame(0, $this->check()['raised']);

        $this->now += 60;
        $this->assertSame(Problem::WITHOUT_WORKER, $this->check()['open'][0]->rule);
        $this->now += 60;
        $this->assertSame(0, $this->check()['raised']);
        $this->now += 3600;
        $this->assertSame(1, $this->check()['raised']);

        $this->manager->clear();
        $this->assertSame(1, $this->check()['resolved']);
        $this->assertSame(0, $this->check()['resolved']);

        $this->assertSame([
            '[Shop] Queue default has no worker',
            '[Shop] Reminder: Queue default has no worker',
            '[Shop] Solved: Queue default has no worker',
        ], $this->mails);
        $this->assertCount(3, $this->signals);
        $this->assertTrue($this->signals[1]->reminder);
        $this->assertInstanceOf(AlertResolved::class, $this->signals[2]);
    }

    public function testAFailedMailIsSentAgainWithoutASecondSignal(): void
    {
        $this->manager->push(new FlakyJob());
        $this->now += 60;
        $this->mailWorks = false;
        $this->check();
        $this->check();
        $this->assertSame([], $this->mails);

        $this->mailWorks = true;
        $this->check();
        $this->check();

        $this->assertSame(['[Shop] Queue default has no worker'], $this->mails);
        $this->assertCount(1, $this->signals);
    }

    public function testFailedJobsRaiseAnAlertPerQueue(): void
    {
        $tally = new Tally('database', 'payments', 'App\Charge', $this->now - $this->now % 60);
        $tally->failed = 10;
        $this->store()->record([$tally], []);

        $open = $this->check()['open'];

        $this->assertSame([[Problem::FAILED_JOBS, 'payments']], array_map(static fn(Problem $problem): array => [$problem->rule, $problem->queue], $open));
        $this->now += 600;
        $this->assertSame(1, $this->check()['resolved']);
    }

    public function testPausedQueuesAndDisabledRulesStayQuiet(): void
    {
        $this->manager->push(new FlakyJob());
        $this->manager->push((new FlakyJob())->onQueue('slow'));
        $this->manager->pause('default');
        $this->configure('cynosure', ['alerts' => ['queues' => ['slow' => ['without_worker' => null, 'wait_time' => null]]]]);
        $this->now += 5000;

        $this->assertSame([], $this->check()['open']);
    }

    public function testAWebhookGetsTheAlertWhenMailIsDown(): void
    {
        $this->configure('cynosure', ['alerts' => ['mail' => ['ops@example.com'], 'webhooks' => ['https://hooks.test/a']]]);
        $this->mailWorks = false;
        $this->manager->push(new FlakyJob());
        $this->now += 60;
        $this->check();
        $this->check();

        $this->assertSame(['https://hooks.test/a Queue default has no worker'], $this->posts);
    }

    public function testTooManyWaitingJobsRaiseAnAlertWhenTheRuleIsSet(): void
    {
        $this->configure('cynosure', ['alerts' => ['rules' => ['waiting_jobs' => 3]]]);
        $this->manager->pushMany([new FlakyJob(), new FlakyJob()]);
        $this->assertSame([], $this->check()['open']);

        $this->manager->push(new FlakyJob());
        $this->assertSame([Problem::WAITING_JOBS], array_column($this->check()['open'], 'rule'));
    }

    public function testEveryCheckRemembersTheWaitingJobs(): void
    {
        $this->manager->pushMany([new FlakyJob(), new FlakyJob()]);
        $this->check();
        $this->manager->push(new FlakyJob());
        $this->check();

        $this->assertSame([$this->now - $this->now % 60 => 3], $this->store()->backlog(0, 60));
    }

    public function testAnUnreachableConnectionDoesNotSolveItsOtherAlerts(): void
    {
        $this->manager->push(new FlakyJob());
        $this->now += 60;
        $this->check();
        $this->pdo->exec('ALTER TABLE queue_jobs RENAME TO away');

        $result = $this->check();
        $this->assertSame([Problem::UNREACHABLE], array_column($result['open'], 'rule'));
        $this->assertSame(0, $result['resolved']);
        $this->assertCount(2, $this->store()->openAlerts());

        $this->pdo->exec('ALTER TABLE away RENAME TO queue_jobs');
        $this->assertSame(1, $this->check()['resolved']);
    }
}
