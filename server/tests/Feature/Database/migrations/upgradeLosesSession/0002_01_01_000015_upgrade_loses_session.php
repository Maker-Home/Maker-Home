<?php

/*
 * For the tests only: a migration, run outside a transaction, that has another session end the
 * upgrade's own as its last act, as a dropped connection would between two migrations. What comes next
 * is the insert into Laravel's record of migrations, sent outside any transaction, so the upgrade can be
 * seen to stop rather than carry on in a new session without its lock.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run outside a transaction, so the session ends between this migration and its record. The value is
     * set here and not by redeclaring the property, which the framework declares untyped.
     */
    public function __construct()
    {
        $this->withinTransaction = false;
    }

    /**
     * Have another session end this one.
     */
    public function up(): void
    {
        $own = DB::selectOne('SELECT pg_backend_pid() AS pid');
        $other = new PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $other->prepare('SELECT pg_terminate_backend(?, 10000)')->execute([is_object($own) ? (int) ($own->pid ?? 0) : 0]);
    }
};
