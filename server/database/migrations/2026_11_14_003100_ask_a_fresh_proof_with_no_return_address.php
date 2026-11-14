<?php

/*
 * A fresh proof can be asked with no address to send the browser back to and no client's state
 * (docs/design.md SEC-59, API-13, D199): a first-party frontend asks it for its own dialog, and it is
 * given only through the operations that frontend calls, never on the server's proof page. Both columns
 * are opened to null; every proof stored before keeps the address and the state it was asked with.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Open the two columns to null.
     */
    public function up(): void
    {
        Schema::table('fresh_proofs', function (Blueprint $table): void {
            $table->text('return_address')->nullable()->change();
            $table->text('state')->nullable()->change();
        });
    }
};
