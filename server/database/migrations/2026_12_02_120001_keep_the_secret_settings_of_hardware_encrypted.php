<?php

/*
 * The secret settings of a piece of hardware (docs/design.md HW-17, SEC-64): `hardware.encrypted_settings`,
 * the text of each secret setting that is set, by name, as JSON encrypted under the keyring. Null while
 * none is set. The settings column keeps true in a secret's place.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('hardware', function (Blueprint $table): void {
            $table->text('encrypted_settings')->nullable();
        });
    }
};
