<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DocumentsSeeder extends Seeder
{
    public function run(): void
    {
        $documents = [
            1 => 'SEF',
            2 => 'GENERAL',
            3 => 'TRUST',
        ];

        foreach ($documents as $id => $name) {
            DB::table('documents')->updateOrInsert(
                ['id' => $id],
                ['name' => $name]
            );
        }
    }
}
