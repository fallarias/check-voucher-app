<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OfficesSeeder extends Seeder
{
    public function run(): void
    {
        $offices = [
            1 => 'Office name 1',
            2 => 'Office name 2',
        ];

        foreach ($offices as $id => $name) {
            DB::table('offices')->updateOrInsert(
                ['id' => $id],
                ['name' => $name]
            );
        }
    }
}
