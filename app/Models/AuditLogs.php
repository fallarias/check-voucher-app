<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class AuditLogs extends Model
{
    protected $fillable = [
        'message',
        'type',
        'voucher_id',
        'user_id',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id'); // Adjust 'user_id' if your column name differs
    }

    public function voucher()
    {
        return $this->belongsTo(Vouchers::class, 'voucher_id'); // Adjust 'user_id' if your column name differs
    }

    public static function newVoucher(int $voucherId): self
    {
        return self::add('New voucher added to the waiting list.', 'New Voucher', $voucherId);
    }

    public static function processing(int $voucherId, int $userId): self
    {
        return self::add('Voucher moved from waiting to processing.', 'Processing Voucher', $voucherId, $userId);
    }

    public static function forAdvice(int $voucherId, int $userId): self
    {
        return self::add('Voucher moved to for-advice.', 'For Advice', $voucherId, $userId);
    }

    public static function releasing(int $voucherId, int $userId): self
    {
        return self::add('Voucher is ready for release and claiming by the payee.', 'Releasing', $voucherId, $userId);
    }

    /** $checkDate is 'Y-m-d', or null when the check number was saved without one (release dialog). */
    public static function checkNumberAdded(int $voucherId, int $userId, string $checkNumber, ?string $checkDate = null): self
    {
        $dated = $checkDate !== null && $checkDate !== ''
            ? ' (check date ' . Carbon::createFromFormat('Y-m-d', $checkDate)->format('M d, Y') . ')'
            : '';

        return self::add("Check number {$checkNumber}{$dated} added to the voucher.", 'Check Number', $voucherId, $userId);
    }

    public static function amountChanged(int $voucherId, int $userId, float $from, float $to): self
    {
        $fmt = fn (float $n) => '₱' . number_format($n, 2);

        return self::add("Amount changed from {$fmt($from)} to {$fmt($to)}.", 'Amount', $voucherId, $userId);
    }

    /** $message lists only the changed fields: "Field: old -> new; Field: old -> new". */
    public static function edited(int $voucherId, int $userId, string $message): self
    {
        return self::add($message, 'Edit', $voucherId, $userId);
    }

    /** $newCheckNumber is the check number of the replacement voucher, or null when none was created. */
    public static function cancelled(int $voucherId, int $userId, ?string $newCheckNumber = null): self
    {
        $message = $newCheckNumber !== null && $newCheckNumber !== ''
            ? "Voucher cancelled and replaced by a new voucher with check number {$newCheckNumber}."
            : 'Voucher cancelled.';

        return self::add($message, 'Cancelled', $voucherId, $userId);
    }

    private static function add(string $message, string $type, int $voucherId, ?int $userId = null): self
    {
        return self::create([
            'message'    => $message,
            'type'       => $type,
            'voucher_id' => $voucherId,
            'user_id'    => $userId,
        ]);
    }
}
