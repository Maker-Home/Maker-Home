<?php

/*
 * What each payment plugin is used for is the matrix of the payment settings (docs/design.md PAY-4), which
 * also keeps the order a checkout shows them in, so the setting that only put the plugins on offer in order
 * is no longer declared, and its stored value is deleted. An admin gives each plugin its yes in the payment
 * settings.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Delete the stored value of the setting that is no longer declared.
     */
    public function up(): void
    {
        DB::table('settings')->where('name', 'checkoutPluginOrder')->delete();
    }
};
