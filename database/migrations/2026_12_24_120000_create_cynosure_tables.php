<?php

use Phaseolies\Support\Facades\Schema;
use Phaseolies\Database\Migration\Migration;
use Phaseolies\Database\Migration\Blueprint;

return new class extends Migration
{
    /**
     * Run the migrations
     *
     * @return void
     */
    public function up(): void
    {
        $schema = Schema::connection(config('cynosure.database'));

        $schema->create('cynosure_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('series', 32);
            $table->unsignedInteger('period');
            $table->unsignedInteger('bucket');
            $table->string('connection', 100);
            $table->string('queue', 191);
            $table->string('job_class', 191);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('released')->default(0);
            $table->unsignedInteger('lost')->default(0);
            $table->unsignedBigInteger('runtime_total')->default(0);
            $table->unsignedBigInteger('runtime_max')->default(0);
            $table->unsignedBigInteger('wait_total')->default(0);
            $table->unsignedInteger('wait_count')->default(0);
            $table->unsignedInteger('wait_max')->default(0);
            $table->unique(['series', 'period', 'bucket']);
            $table->index(['period', 'bucket']);
        });

        $schema->create('cynosure_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('connection', 100);
            $table->string('queue', 191);
            $table->string('job_class', 191);
            $table->string('job_id', 100)->nullable();
            $table->string('status', 20);
            $table->unsignedInteger('attempt')->default(1);
            $table->unsignedBigInteger('runtime')->nullable();
            $table->unsignedInteger('waited')->nullable();
            $table->string('failed_id', 100)->nullable();
            $table->string('exception_class', 191)->nullable();
            $table->text('message')->nullable();
            $table->string('worker', 191);
            $table->unsignedInteger('finished_at');
            $table->index(['status', 'finished_at']);
            $table->index(['queue', 'id']);
            $table->index(['job_class', 'id']);
        });

        $schema->create('cynosure_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('open_key', 32)->nullable()->unique();
            $table->string('rule', 50);
            $table->string('connection', 100);
            $table->string('queue', 191)->nullable();
            $table->text('message');
            $table->unsignedInteger('opened_at');
            $table->unsignedInteger('notified_at')->default(0);
            $table->unsignedInteger('resolved_at')->nullable();
            $table->index('resolved_at');
        });
    }

    /**
     * Reverse the migrations
     *
     * @return void
     */
    public function down(): void
    {
        $schema = Schema::connection(config('cynosure.database'));

        $schema->dropIfExists('cynosure_metrics');
        $schema->dropIfExists('cynosure_jobs');
        $schema->dropIfExists('cynosure_alerts');
    }
};
