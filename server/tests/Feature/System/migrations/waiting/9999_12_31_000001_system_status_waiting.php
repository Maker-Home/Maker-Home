<?php

/*
 * For the tests only: a migration the code holds and that is never applied, so the system's status can be
 * seen to say the database is behind the code and to list it as waiting.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make a table; no test applies it.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE system_status_waiting (id bigserial PRIMARY KEY)');
    }
};
