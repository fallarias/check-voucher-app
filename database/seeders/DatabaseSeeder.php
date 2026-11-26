<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'Admin',
            'email' => 'admin@gmail.com',
            'role' => 'Admin',
            'status' => 'Active',
        ]);

        $names = [
            'Roldan T. Aceitunas', 'Mary Grace E. Hollesca', 'Glenda S. Azogue'
        ];

        foreach ($names as $name) {
            User::updateOrInsert([
                'name'           => $name,
                'email'          => Str::slug($name, '.') . '@gmail.com',
                'password'       => Hash::make('CheckVoucherSystem'),
                'role'           => 'Employee',
                'status'         => 'active', // mix of both
            ]);
        }
    }
}
