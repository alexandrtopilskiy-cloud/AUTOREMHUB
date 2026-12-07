<?php

declare(strict_types=1);

namespace App\Console\Commands\Edo;

use App\Jobs\Edo\EdoWorkerProbeJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

final class CheckEdoQueueCommand extends Command
{
    protected $signature = 'edo:queue-check
        {--queue=edo : Проверяемая очередь}
        {--timeout=90 : Сколько секунд ждать воркер (1–600)}
        {--revision= : Ожидаемый Git SHA; по умолчанию из REVISION релиза}';

    protected $description = 'Проверяет, что очередь ЭДО обслуживает воркер текущего релиза';

    public function handle(): int
    {
        $connection = (string) config('queue.default');
        $driver = (string) config('queue.connections.' . $connection . '.driver');
        if ($driver === '' || in_array($driver, ['sync', 'null', 'deferred', 'background'], true)) {
            $this->error('Нужна асинхронная очередь: проверьте QUEUE_CONNECTION и настройки queue:work.');

            return self::FAILURE;
        }

        $queue = trim((string) $this->option('queue'));
        $timeout = filter_var($this->option('timeout'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 600],
        ]);
        $revision = trim((string) $this->option('revision'));
        $revisionFile = base_path('../REVISION');
        if ($revision === '' && File::isFile($revisionFile)) {
            $revision = trim(File::get($revisionFile));
        }
        if ($queue === '' || $timeout === false || !preg_match('/\A[0-9a-f]{40,64}\z/i', $revision)) {
            $this->error('Укажите очередь, timeout от 1 до 600 секунд и Git SHA релиза (--revision).');

            return self::FAILURE;
        }

        $token = (string) Str::uuid();
        $key = EdoWorkerProbeJob::cacheKey($token);
        try {
            // Дать простаивающему старому воркеру завершить цикл и увидеть queue:restart.
            $job = (new EdoWorkerProbeJob($token))->onConnection($connection)->onQueue($queue);
            Queue::connection($connection)->later(3, $job, '', $queue);
            $deadline = microtime(true) + $timeout;

            do {
                $result = Cache::get($key);
                if (is_array($result)) {
                    if (($result['revision'] ?? null) !== $revision || ($result['queue'] ?? null) !== $queue) {
                        $this->error(
                            'Ответил воркер другого релиза/очереди. Проверьте current в конфигурации Supervisor.',
                        );

                        return self::FAILURE;
                    }
                    $this->info("Очередь {$queue}: воркер нового релиза {$revision} работает; PID {$result['pid']}.");

                    return self::SUCCESS;
                }
                usleep(250_000);
            } while (microtime(true) < $deadline);

            $this->error(
                "Нет ответа очереди {$queue} за {$timeout} с. Проверьте queue:work --queue={$queue} и Supervisor.",
            );

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Проверка очереди ЭДО не выполнена: ' . $exception->getMessage());

            return self::FAILURE;
        } finally {
            Cache::forget($key);
        }
    }
}
