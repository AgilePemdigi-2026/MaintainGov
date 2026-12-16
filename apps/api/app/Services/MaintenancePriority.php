<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/** P3 policy. Laravel is authoritative for persisted scores of identified cases. */
final class MaintenancePriority
{
    public const MODEL = 'p3-rational-v1';
    public const RECURRENCE_MODEL = 'p3-rational-recurrence-v1';

    public static function score(string $severity, int $frequency): float
    {
        $s = match (strtolower($severity)) {
            'low' => 1, 'medium' => 2, 'high' => 3,
            default => throw new LogicException('Invalid priority severity.'),
        };
        if ($frequency < 1) throw new LogicException('Priority requires positive evidence frequency.');
        return round(7 * $s / 3 + 3 * ($frequency / ($frequency + 10)), 2, PHP_ROUND_HALF_EVEN);
    }

    /** Caller holds the case lock, or created the case in this transaction.
     * Only pending cases may change automatically. Legacy/manual scores stay
     * untouched until an explicit eligible consolidation or recurrence.
     */
    public static function writePending(int $caseId, string $severity, int $frequency, bool $recurrence = false): void
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Priority requires a transaction.');
        $value = self::score($severity, $frequency);
        $case = DB::table('maintenance_case')->where('case_id', $caseId)->lockForUpdate()->first();
        if (! $case || $case->status_validasi !== 'Pending' || strtolower($case->severity) !== strtolower($severity)
            || DB::table('maintenance_backlog')->where('case_id', $caseId)->exists()) {
            throw new LogicException('Automatic priority update requires a pending case without backlog.');
        }
        DB::table('maintenance_case')->where('case_id', $caseId)->update([
            'priority_score' => $value,
            'analytical_priority_score' => $value,
            'priority_model' => $recurrence ? self::RECURRENCE_MODEL : self::MODEL,
            'priority_frequency' => $frequency,
            'priority_input_severity' => strtolower($severity),
        ]);
    }
}
