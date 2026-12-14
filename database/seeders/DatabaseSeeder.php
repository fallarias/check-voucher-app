<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /** Password of the seeded Employee accounts (also used by EmployeePasswordCardSeeder). */
    public const EMPLOYEE_PASSWORD = 'CheckVoucherSystem';

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        // Admin: no password_card (the card never shows or stores an Admin password)
        User::factory()->create([
            'name' => 'Admin',
            'email' => 'admin@gmail.com',
            'role' => 'Admin',
            'status' => 'Active',
        ]);

        $names = [
            'Roldan T. Aceitunas', 'Mary Grace E. Hollesca', 'Glenda S. Azogue'
        ];

        $this->call([
            DocumentsSeeder::class,
            FundsSeeder::class,
            OfficesSeeder::class,
            VouchersSeeder::class,
        ]);

        foreach ($names as $name) {
            User::updateOrInsert([
                'name'           => $name,
                'email'          => Str::slug($name, '.') . '@gmail.com',
                'password'       => Hash::make(self::EMPLOYEE_PASSWORD),
                // updateOrInsert() skips the model casts, so this is encrypted by hand
                // (Crypt::encryptString is exactly what the 'encrypted' cast uses)
                'password_card'  => Crypt::encryptString(self::EMPLOYEE_PASSWORD),
                'role'           => 'Employee',
                'status'         => 'active', // mix of both
            ]);
        }
    }
}
