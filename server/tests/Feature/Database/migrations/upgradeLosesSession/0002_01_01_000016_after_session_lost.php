<?php

/*
 * For the tests only: the migration after one that lost the upgrade's session, which must never apply in
 * a session that does not hold the upgrade lock.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make a table the test looks for.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE after_session_lost (id integer PRIMARY KEY)');
    }
};
