<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /** The demo data and nothing else; the command refuses to run outside local and testing. */
    public function run(): void
    {
        if (Artisan::call('shoplite:demo', [], $this->command->getOutput()) !== 0) {
            throw new RuntimeException('shoplite:demo failed; its message is above.');
        }
    }
}
