<?php

/*
 * Whether a document must be signed is a property of the document (docs/design.md CNT-7, AGR-1, AGR-3): a
 * document that must be signed is an agreement, with the terms an agreement has, from which day it holds a
 * membership at pending until it is signed and how many days a signature counts. A version of such a document
 * may name the day by which everyone signs it again.
 *
 * `documents.signing` is added empty, filled false for every document on file, and only then made required, with
 * no default (R51). The two terms are null, the lifetime is held to 1 to 36,525 days, and a document that need
 * not be signed holds neither, and a document that must be signed is for everyone: it names no audience. Every
 * document on file need not be signed once filled, so each check holds over the rows there are. `document_versions.sign_again_by` is null for none. No row but each document's
 * `signing` is written, and no audit entry is altered.
 *
 * The answers of making a document and of publishing a version of one now say whether the document must be
 * signed, so their kept answers are removed, and Laravel's cache is emptied. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operations whose answers were kept for a repeat. */
    private const array KEPT_ANSWERS = ['createDocument', 'publishDocumentVersion'];

    /**
     * Add the document's signing and its terms and the version's day, fill signing, and hold them with checks.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('documents', 'signing')) {
            Schema::table('documents', function (Blueprint $table): void {
                $table->boolean('signing')->nullable();
                $table->date('signing_holds_memberships_from')->nullable();
                $table->integer('signing_lifetime_days')->nullable();
            });
        }
        DB::statement('UPDATE documents SET signing = false WHERE signing IS NULL');
        DB::statement('ALTER TABLE documents ALTER COLUMN signing SET NOT NULL');
        DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_signing_lifetime_in_bounds');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_signing_lifetime_in_bounds CHECK (signing_lifetime_days IS NULL OR signing_lifetime_days BETWEEN 1 AND 36525)');
        DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_signing_terms_only_when_signed');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_signing_terms_only_when_signed CHECK (signing OR (signing_holds_memberships_from IS NULL AND signing_lifetime_days IS NULL))');
        DB::statement('ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_signed_for_everyone');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_signed_for_everyone CHECK (NOT signing OR audience_set IS NULL)');
        if (! Schema::hasColumn('document_versions', 'sign_again_by')) {
            Schema::table('document_versions', function (Blueprint $table): void {
                $table->date('sign_again_by')->nullable();
            });
        }

        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');
    }
};
