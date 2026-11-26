<?php

namespace App\Support;

use App\Models\AuditLogs;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Voucher Logs search, done in SQL. Shared by the Voucher Logs page (PageController)
 * and the Excel export (VoucherLogExportController), so both use exactly the same rule.
 *
 * Same rule the page had in the browser: the text is split into words, and EVERY word must
 * appear somewhere in at least one of these:
 *   - the name shown on the row (the employee's name, or the voucher's "submitted by" for a client log)
 *   - the message
 *   - the type
 *   - the particulars of the voucher
 *   - the date, written like the page shows it: "Nov 05, 2026"
 *
 * The Duration column is NOT searched: it is worked out in PHP from several logs, so SQL cannot see it.
 */
class VoucherLogSearch
{
    /** More words than this are ignored (keeps one search from becoming a huge query). */
    public const MAX_TERMS = 10;

    /** @return string[] */
    public static function terms(string $search): array
    {
        $terms = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique($terms)), 0, self::MAX_TERMS);
    }

    /**
     * audit_logs query with the search applied. No select() is set here, so the caller decides
     * the columns. The vouchers / users tables are joined only when there is something to search.
     */
    public static function query(string $search): Builder
    {
        $query = AuditLogs::query();
        $terms = self::terms($search);

        if (! $terms) {
            return $query;
        }

        $query->join('vouchers', 'vouchers.id', '=', 'audit_logs.voucher_id')
            ->leftJoin('users', 'users.id', '=', 'audit_logs.user_id');

        foreach ($terms as $term) {
            // the typed % and _ are plain characters, not wildcards
            $like = '%' . addcslashes($term, '\\%_') . '%';

            $query->where(function ($q) use ($like) {
                $q->where('audit_logs.message', 'like', $like)
                    ->orWhere('audit_logs.type', 'like', $like)
                    ->orWhere('vouchers.particulars', 'like', $like)
                    ->orWhereRaw("COALESCE(NULLIF(users.name, ''), vouchers.submitted_by) LIKE ?", [$like])
                    ->orWhereRaw("DATE_FORMAT(audit_logs.created_at, '%b %d, %Y') LIKE ?", [$like]);
            });
        }

        return $query;
    }

    /**
     * Every voucher that has at least one log line matching the search (all of them when the
     * search is empty). This is what the Excel export uses.
     *
     * @return int[]
     */
    public static function voucherIds(string $search): array
    {
        return self::query($search)
            ->distinct()
            ->pluck('audit_logs.voucher_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
