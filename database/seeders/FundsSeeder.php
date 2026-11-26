<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FundsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $funds = [
            1 => 'Office name 1',
            2 => 'Office name 2',
        ];

        foreach ($funds as $id => $name) {
            DB::table('funds')->updateOrInsert(
                ['id' => $id],
                ['name' => $name]
            );
        }
    }
}
