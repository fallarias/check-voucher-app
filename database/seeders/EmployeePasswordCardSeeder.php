<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * One-time fill of users.password_card for the Employee accounts that already exist
 * (Active and Inactive). Run it alone:
 *
 *     php artisan db:seed --class=EmployeePasswordCardSeeder
 *
 * Rules:
 *  - Only Employee accounts. Admin accounts are never read or changed.
 *  - Only the password_card column is written. The hashed `password` (the one login uses),
 *    updated_at and every other column stay exactly as they are.
 *  - An account that already has a password_card is skipped, so a password that was set
 *    later in Manage Accounts is never overwritten.
 *  - The copy is saved ONLY when the account's real hashed password really is the seeder
 *    password (checked with Hash::check). An account whose password is different is skipped
 *    and listed, so the card can never show a password that does not work.
 *
 * Safe to run more than once.
 */
class EmployeePasswordCardSeeder extends Seeder
{
    public function run(): void
    {
        $plain = DatabaseSeeder::EMPLOYEE_PASSWORD;

        $filled = 0;
        $already = 0;
        $different = [];

        $employees = DB::table('users')
            ->whereRaw('LOWER(role) = ?', ['employee'])
            ->orderBy('id')
            ->get(['id', 'email', 'password', 'password_card']);

        foreach ($employees as $row) {
            if (trim((string) $row->password_card) !== '') {
                $already++;
                continue;
            }

            try {
                $matches = Hash::check($plain, (string) $row->password);
            } catch (Throwable) {
                $matches = false; // a hash this app cannot verify: leave it alone
            }

            if (! $matches) {
                $different[] = $row->email;
                continue;
            }

            // Only this one column; no model, so updated_at is not touched either
            DB::table('users')
                ->where('id', $row->id)
                ->update(['password_card' => Crypt::encryptString($plain)]);

            $filled++;
        }

        $this->command->info("EmployeePasswordCardSeeder: saved a copy for {$filled} Employee account(s), {$already} already had one.");

        if ($different) {
            $this->command->warn(
                count($different) . ' Employee account(s) do not use the seeder password, so they were left empty. '
                . 'Set a new password for each one in Manage Accounts: ' . implode(', ', $different)
            );
        }
    }
}
