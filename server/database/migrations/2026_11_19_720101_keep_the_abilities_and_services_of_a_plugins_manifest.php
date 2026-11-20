<?php

/*
 * A plugin's record keeps, beside the version and the fingerprint of the manifest it runs with, the keys
 * of the abilities and the core services that manifest names (docs/design.md SEC-25), so the audit entry
 * of an update that changes the manifest holds what it gained and lost. Both are null until the record
 * keeps a manifest.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns.
     */
    public function up(): void
    {
        Schema::table('plugins', function (Blueprint $table): void {
            $table->text('manifest_abilities')->nullable();
            $table->text('manifest_services')->nullable();
        });
    }
};
