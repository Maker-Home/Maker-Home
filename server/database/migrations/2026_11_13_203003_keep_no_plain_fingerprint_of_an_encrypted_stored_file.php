<?php

/*
 * A stored file kept encrypted keeps no fingerprint of its plain bytes (docs/design.md SEC-4, AUD-9): the
 * SHA-256 of what was sent, unkeyed and in clear in the row and in its audit entry, let anyone who reads
 * either confirm a guessed document, and the sealed stream already proves the bytes. So the column may be
 * empty, and is for every file kept encrypted from now on; a file kept as it is still has its fingerprint.
 * A row written before loses its fingerprint in the migration after this one, through the audit path.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let the fingerprint be empty.
     */
    public function up(): void
    {
        Schema::table('stored_files', function (Blueprint $table): void {
            $table->text('sha256')->nullable()->change();
        });
    }
};
