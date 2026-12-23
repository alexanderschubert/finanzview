<?php

namespace App\Support;

use Carbon\Carbon;
use DateTimeInterface;

/**
 * Datumsfelder ohne Uhrzeit im Backup immer als „2026-12-19“.
 *
 * Ältere Backups enthalten Mitternacht der App-Zeitzone in UTC
 * („2026-12-18T23:00:00.000000Z“). Ohne Umrechnung würde die Datenbank
 * daraus den Vortag machen.
 */
class BackupDates
{
    private const FIELDS = [
        'transaction_date',
        'start_date',
        'end_date',
        'next_date',
        'period_start',
        'period_end',
        'due_date',
        'paid_date',
    ];

    public static function normalize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::normalize($value);
            } elseif (in_array($key, self::FIELDS, true)) {
                $data[$key] = self::day($value);
            }
        }

        return $data;
    }

    private static function day(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // Nur vollständige Zeitstempel umrechnen, reine Tage bleiben unverändert.
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value)) {
            return $value;
        }

        return Carbon::parse($value)
            ->setTimezone(config('app.timezone'))
            ->toDateString();
    }
}
