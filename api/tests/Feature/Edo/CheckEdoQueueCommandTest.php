<?php

declare(strict_types=1);

namespace Tests\Feature\Edo;

use App\Jobs\Edo\EdoWorkerProbeJob;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

final class CheckEdoQueueCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
        Cache::setDefaultDriver('array');
    }

    public function testChecksActualQueuedJobAndCurrentWorkerRevision(): void
    {
        $revision = str_repeat('a', 40);
        $token = null;
        File::shouldReceive('isFile')->with(base_path('../REVISION'))->once()->andReturnTrue();
        File::shouldReceive('get')->with(base_path('../REVISION'))->once()->andReturn($revision . "\n");
        $this->worker(function (EdoWorkerProbeJob $job) use (&$token): void {
            $token = $job->token;
            $job->handle();
        });

        $this->artisan('edo:queue-check', ['--revision' => $revision])
            ->expectsOutputToContain('воркер нового релиза')->assertSuccessful();
        $this->assertNotNull($token);
        $this->assertNull(Cache::get(EdoWorkerProbeJob::cacheKey($token)));
    }

    public function testOldWorkerRevisionFailsDeploymentCheck(): void
    {
        $this->worker(function (EdoWorkerProbeJob $job): void {
            Cache::put(EdoWorkerProbeJob::cacheKey($job->token), [
                'revision' => str_repeat('b', 40), 'queue' => 'edo', 'pid' => 123,
            ], 300);
        });

        $this->artisan('edo:queue-check', ['--revision' => str_repeat('a', 40)])
            ->expectsOutputToContain('воркер другого релиза')->assertFailed();
    }

    public function testNoWorkerResponseFailsRatherThanReportingSuccessfulRestart(): void
    {
        $this->worker(static function (EdoWorkerProbeJob $job): void {
        });

        $this->artisan('edo:queue-check', ['--revision' => str_repeat('a', 40), '--timeout' => 1])
            ->expectsOutputToContain('Нет ответа очереди edo')->assertFailed();
    }

    public function testSynchronousDriverCannotImpersonateAnEdoWorker(): void
    {
        config(['queue.default' => 'sync', 'queue.connections.sync.driver' => 'sync']);
        Queue::shouldReceive('connection')->never();

        $this->artisan('edo:queue-check', ['--revision' => str_repeat('a', 40)])
            ->expectsOutputToContain('Нужна асинхронная очередь')->assertFailed();
    }

    public function testInvalidTimeoutAndRevisionDoNotEnqueueAJob(): void
    {
        Queue::shouldReceive('connection')->never();
        $this->artisan('edo:queue-check', ['--revision' => 'invalid', '--timeout' => -1])->assertFailed();
    }

    private function worker(callable $run): void
    {
        $connection = Mockery::mock(QueueContract::class);
        Queue::shouldReceive('connection')->once()->with('database')->andReturn($connection);
        $connection->shouldReceive('later')->once()->andReturnUsing(
            function ($delay, EdoWorkerProbeJob $job, $data, $queue) use ($run): string {
                $this->assertSame(3, $delay);
                $this->assertSame('edo', $queue);
                $this->assertSame('database', $job->connection);
                $this->assertSame('edo', $job->queue);
                $run($job);

                return 'probe-job';
            },
        );
    }
}
