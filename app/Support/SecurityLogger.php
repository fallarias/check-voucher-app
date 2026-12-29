<?php

namespace App\Support;

use App\Models\SecurityLogs;
use Illuminate\Support\Facades\Cache;

/**
 * Security audit log: login, logout, the Receive / To be Advise / Release buttons
 * and the account actions. Replaces security_log.php.
 */
class SecurityLogger
{
    /**
     * Writes one row to security_logs. Throws on failure, so call it inside
     * a DB::transaction() when the log must succeed together with the change.
     */
    public static function record(
        int $userId,
        string $action,
        ?int $voucherId = null,
        string $details = '',
        array $changes = []
    ): void {
        $request = request();
        $ip = self::clientIp();
        $ua = (string) $request->userAgent();

        SecurityLogs::create([
            'user_id'     => $userId,
            'action'      => mb_substr($action, 0, 30),
            'method'      => mb_substr($request->method() ?: 'CLI', 0, 20),
            'url'         => mb_substr($request->getRequestUri(), 0, 255),
            'voucher_id'  => $voucherId,
            'details'     => $details,
            'ip_address'  => $ip,
            'mac_address' => self::macAddress($ip),
            'device_type' => self::deviceType($ua),
            'user_agent'  => mb_substr($ua, 0, 255),
            'changes'     => $changes,
            'created_at'  => now(), // SecurityLogs has timestamps off, so the date is set here
        ]);
    }

    /** Actions logged: voucher_receive, voucher_advise, voucher_release */
    public static function voucherStatus(int $userId, int $voucherId, string $oldStatus, string $newStatus): void
    {
        $action = match ($newStatus) {
            'received' => 'voucher_receive',
            'release'  => 'voucher_release',
            default    => 'voucher_advise',
        };

        self::record(
            $userId,
            $action,
            $voucherId,
            "Status changed from '{$oldStatus}' to '{$newStatus}'.",
            ['status' => ['from' => $oldStatus, 'to' => $newStatus]]
        );
    }

    public static function login(int $userId): void
    {
        self::record($userId, 'login', null, 'User logged in.');
    }

    public static function logout(int $userId): void
    {
        self::record($userId, 'logout', null, 'User logged out.');
    }

    private static function clientIp(): string
    {
        // Laravel only trusts forwarding headers if you configure trusted proxies,
        // so by default this is the real connection address, like REMOTE_ADDR before.
        $ip = (string) request()->ip();

        // XAMPP on the same machine reports localhost as ::1
        if ($ip === '::1') {
            $ip = '127.0.0.1';
        }

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
    }

    private static function macAddress(string $ip): string
    {
        if ($ip === '127.0.0.1') {
            return 'localhost';
        }

        // Only a validated IPv4 address (digits and dots) ever reaches the command
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return 'unknown';
        }

        // Look it up once an hour per address instead of on every click
        return Cache::remember("security:mac:{$ip}", now()->addHour(), function () use ($ip) {
            if (! function_exists('shell_exec')) {
                return 'unknown';
            }

            $out = @shell_exec('arp -a ' . $ip);

            if ($out && preg_match('/\b([0-9a-f]{2}(?:[-:][0-9a-f]{2}){5})\b/i', $out, $m)) {
                return strtoupper(str_replace('-', ':', $m[1]));
            }

            return 'unknown';
        });
    }

    private static function deviceType(string $userAgent): string
    {
        if ($userAgent === '') {
            return 'Unknown';
        }
        if (preg_match('/ipad|tablet|kindle|playbook|silk|android(?!.*mobile)/i', $userAgent)) {
            return 'Tablet';
        }
        if (preg_match('/mobi|android|iphone|ipod|windows phone/i', $userAgent)) {
            return 'Mobile';
        }

        return 'Desktop';
    }
}
