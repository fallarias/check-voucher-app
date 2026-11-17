<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Step durations of the Voucher Logs. Shared by the Voucher Logs page (PageController)
 * and the Excel export (VoucherLogExportController), so the rules exist only once.
 *
 * stepDurations() was moved here from PageController as it was (renamed forLogs()).
 * The counting rules (working hours, overtime, weekends) still live in App\Support\WorkingTime.
 */
class VoucherLogDurations
{
    /** Log type of a step => log type of the step that closes it. */
    private const STEP_ENDS = [
        'New Voucher'        => 'Processing Voucher', // closed by the Receive click
        'Processing Voucher' => 'For Advice',         // closed by the To Be Advise click
        'For Advice'         => 'Releasing',          // closed by the Release click
    ];

    /** Log types made by an employee click: Receive, To Be Advise, Release. */
    private const CLICK_TYPES = ['Processing Voucher', 'For Advice', 'Releasing'];

    /**
     * log id => log time. created_at is filled by the database; it is read as Manila time,
     * like the old page did (this is the loop that used to sit in admin_voucher_logs_display).
     *
     * @param  iterable<\App\Models\AuditLogs>  $logs
     * @return array<int, Carbon>
     */
    public static function times($logs): array
    {
        $times = [];
        foreach ($logs as $log) {
            $times[$log->id] = Carbon::parse($log->getRawOriginal('created_at'), 'Asia/Manila');
        }

        return $times;
    }

    /**
     * Duration of each step a voucher was IN, worked out from the logs of the same voucher
     * (nothing is stored, so old data is correct too). It is filled in only when the next step exists:
     *
     *   New Voucher log         = created        -> Receive click        (Processing Voucher log)
     *   Processing Voucher log  = Receive click  -> To Be Advise click   (For Advice log)
     *   For Advice log          = To Be Advise   -> Release click        (Releasing log)
     *
     * Releasing and every other log (Check Number, Amount, Cancelled) never get a duration, and a
     * cancelled voucher never reaches its next step, so its open step stays empty.
     * The counting rules (working hours, overtime, weekends) live in App\Support\WorkingTime.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\AuditLogs>  $logs   all logs, oldest first
     * @param  array<int, Carbon>                                          $times  log id => log time
     * @return array<int, string>                                                  log id => text to show
     */
    public static function forLogs($logs, array $times): array
    {
        $out = [];

        foreach ($logs->groupBy('voucher_id') as $voucherLogs) {
            $first  = []; // log type => first log of that type
            $clicks = []; // times of every employee click of this voucher

            foreach ($voucherLogs as $log) {
                $first[$log->type] ??= $log;

                // only employee actions extend a working day (the client's submit does not)
                if ($log->user_id !== null && in_array($log->type, self::CLICK_TYPES, true)) {
                    $clicks[] = $times[$log->id];
                }
            }

            foreach (self::STEP_ENDS as $type => $nextType) {
                if (! isset($first[$type], $first[$nextType])) {
                    continue; // step still open
                }

                $out[$first[$type]->id] = WorkingTime::format(
                    WorkingTime::seconds($times[$first[$type]->id], $times[$first[$nextType]->id], $clicks)
                );
            }
        }

        return $out;
    }
}
