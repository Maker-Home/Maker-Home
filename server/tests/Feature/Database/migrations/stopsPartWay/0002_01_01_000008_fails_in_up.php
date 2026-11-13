<?php

/*
 * For the tests only: a migration whose up() fails, after a table of its own was made, so the upgrade
 * stops here and the table is rolled back with it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make a table, then fail.
     *
     * @throws RuntimeException Always.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE fails_in_up (id integer PRIMARY KEY)');

        throw new RuntimeException('This migration fails part way.');
    }
};
