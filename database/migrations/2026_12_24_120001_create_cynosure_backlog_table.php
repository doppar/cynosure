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

        $schema->create('cynosure_backlog', function (Blueprint $table) {
            $table->id();
            $table->string('series', 32);
            $table->unsignedInteger('bucket');
            $table->string('connection', 100);
            $table->string('queue', 191);
            $table->unsignedInteger('waiting')->default(0);
            $table->unique(['bucket', 'series']);
        });

        $schema->table('cynosure_jobs', function (Blueprint $table) {
            $table->index('job_id');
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

        if ($schema->hasTable('cynosure_jobs')) {
            $schema->table('cynosure_jobs', function (Blueprint $table) {
                $table->dropIndex(['job_id']);
            });
        }

        $schema->dropIfExists('cynosure_backlog');
    }
};
