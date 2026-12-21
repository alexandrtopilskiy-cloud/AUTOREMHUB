<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StoAvailabilityContract;
use PHPUnit\Framework\TestCase;

final class StoMultiDayTimingTest extends TestCase
{
    public function test_working_minutes_exclude_night_while_post_remains_occupied(): void
    {
        $segment = [
            'start' => '2026-12-25T16:00:00.000Z',
            'end' => '2026-12-26T08:00:00.000Z',
            'reservedMinutes' => 120,
            'workIntervals' => [
                ['start' => '2026-12-25T16:00:00.000Z', 'end' => '2026-12-25T17:00:00.000Z'],
                ['start' => '2026-12-26T07:00:00.000Z', 'end' => '2026-12-26T08:00:00.000Z'],
            ],
        ];
        self::assertTrue(StoAvailabilityContract::validSegmentTiming($segment, 180));
        self::assertFalse(StoAvailabilityContract::validSegmentTiming(array_diff_key($segment, ['workIntervals' => true]), 180));
        self::assertFalse(StoAvailabilityContract::validSegmentTiming(array_replace($segment, ['reservedMinutes' => 960]), 180));
        $segment['workIntervals'][1]['start'] = '2026-12-26T07:15:00.000Z';
        self::assertFalse(StoAvailabilityContract::validSegmentTiming($segment, 180));
    }
}
