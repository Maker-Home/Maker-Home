<?php

/*
 * A version of a document keeps its files whole, their bytes included (docs/design.md CNT-4), and an agreement
 * is signed by whoever may read it, so it may be for a set of people (CNT-7, AGR-1).
 *
 * Each row of `document_version_files` names the stored file that held its bytes by a reference that acts:
 * `stored_file_id`, which a stored file a version lists cannot leave the database while it stands. The text
 * column `stored_file` is dropped. The rows there are now are deleted, since they name stored files that may be
 * gone. The check `documents_signed_for_everyone` is dropped.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delete the rows, trade the stored file's id for a reference to it, and drop the check.
     */
    public function up(): void
    {
        DB::table('document_version_files')->delete();
        Schema::table('document_version_files', function (Blueprint $table): void {
            $table->dropColumn('stored_file');
        });
        Schema::table('document_version_files', function (Blueprint $table): void {
            $table->foreignId('stored_file_id')->constrained('stored_files')->restrictOnDelete();
            $table->index('stored_file_id');
        });
        DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_signed_for_everyone');
    }
};
