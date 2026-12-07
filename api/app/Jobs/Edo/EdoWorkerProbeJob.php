<?php

declare(strict_types=1);

namespace App\Jobs\Edo;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/** Служебная проверка воркера. Документы и внешний API ЭДО не затрагиваются. */
final class EdoWorkerProbeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 10;

    public function __construct(public readonly string $token)
    {
    }

    public static function cacheKey(string $token): string
    {
        return 'edo:worker-probe:' . $token;
    }

    public function handle(): void
    {
        $revisionFile = base_path('../REVISION');
        Cache::put(self::cacheKey($this->token), [
            'revision' => File::isFile($revisionFile) ? trim(File::get($revisionFile)) : null,
            'queue' => $this->queue,
            'pid' => getmypid(),
        ], 300);
    }
}
