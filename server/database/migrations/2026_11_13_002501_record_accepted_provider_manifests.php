<?php

/*
 * A provider's record keeps the version of its folder an admin accepted (docs/design.md SEC-25, INT-2):
 * the version its manifest gave and a SHA-256 fingerprint of the manifest's text, written when an admin
 * gives the provider a state it is handed in. While the folder in place differs from what was accepted,
 * the provider is handed to nothing, until an admin gives it its state again, an audited change. Both are
 * null on a record no admin has enabled since the columns came.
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
        Schema::table('providers', function (Blueprint $table): void {
            $table->text('manifest_version')->nullable();
            $table->text('manifest_hash')->nullable();
        });
    }
};
