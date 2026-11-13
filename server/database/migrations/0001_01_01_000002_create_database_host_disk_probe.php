<?php

/*
 * The probe the disk guard of deferred steps reads: a function through which the database host reports
 * its own free disk (App\Support\Database\DatabaseHostDiskProbe says how and why). Only a superuser can
 * install it, so it is installed here when the account running the migrations is one, as in development.
 * Otherwise nothing is made, the disk shows as unknown, every deferred step refuses, and a superuser runs
 * the statements of that class by hand, then grants the account EXECUTE on the function.
 */

declare(strict_types=1);

use App\Support\Database\DatabaseHostDiskProbe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Install the probe when this account may.
     */
    public function up(): void
    {
        $account = DB::selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user');
        if (! is_object($account) || ($account->rolsuper ?? false) !== true) {
            return;
        }
        foreach (DatabaseHostDiskProbe::installStatements() as $statement) {
            DB::unprepared($statement);
        }
    }
};
