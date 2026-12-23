<?php

/*
 * The files the system keeps (SEC-17, CNT-3, `docs/reference/pluginsAndHooks.md`): what each is for, the record it
 * belongs to, its type as its bytes decided it, its size and fingerprint, where a storage provider keeps
 * it, the size and fingerprint of what that provider keeps, and, for a file kept encrypted, its own key
 * under the keyring. The record it belongs to is named by the purpose and the row, so the column holds no
 * foreign key; nothing reaches a file but through that record. The provider is a reference to its record,
 * so a provider is never switched off while it keeps a file.
 *
 * Like every record table it has no default but its key and public id, and its references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of stored files.
     */
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('purpose');
            $table->bigInteger('owner_id');
            $table->text('file_type');
            $table->bigInteger('size_bytes');
            $table->text('sha256');
            $table->foreignId('provider_id')->constrained('providers');
            $table->text('location');
            $table->bigInteger('kept_size_bytes');
            $table->text('kept_sha256');
            $table->text('encrypted_key')->nullable();
            $table->timestampsTz(6);

            $table->index(['purpose', 'owner_id']);
            $table->unique(['provider_id', 'location']);
        });
    }
};
