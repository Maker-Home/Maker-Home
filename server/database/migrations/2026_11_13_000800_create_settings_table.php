<?php

/*
 * The stored settings (docs/design.md OPS-9, OPS-16, SEC-4): one row for each setting that has been
 * given a value; a declared setting with no row reads its declared default. A record, audited, with a
 * public id, written only by App\Services\Settings\SettingsStore. The value is JSON text. A secret's
 * value is kept apart, encrypted through the keyring, in a column of its own whose audit class is
 * secret, so the trail records that it changed and never what it holds; exactly one of the two columns
 * holds the value.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name')->unique();
            $table->text('value')->nullable();
            $table->text('encrypted_value')->nullable();
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE settings ADD CONSTRAINT settings_one_value CHECK ((value IS NULL) <> (encrypted_value IS NULL))');
    }
};
