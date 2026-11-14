<?php

/*
 * Each invoice and payment an import read in full from a source that gives outlines (docs/design.md MIG-2,
 * MIG-3): the moment the source said it last changed, and whether it was brought here. A later run reads
 * a payer's documents in full again only where one of them has no row, or the source's moment for it now
 * differs, so a run that finds nothing new reads none in full. A record, audited, with a public id; no
 * column has a default and no foreign key acts by itself (R51). The source's id is held as the source gives
 * it, and one that could hold a card's number is never written.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table, its one row for each document of a source, and the check of its kinds.
     */
    public function up(): void
    {
        // Where the plugins' table still has its old name, as the test of its rename builds, the rename carries this key with it.
        $plugins = Schema::hasTable('plugins') ? 'plugins' : 'providers';
        Schema::create('imported_documents', function (Blueprint $table) use ($plugins): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained($plugins);
            $table->text('kind');
            $table->text('source_reference');
            $table->timestampTz('source_changed_at', 6)->nullable();
            $table->boolean('brought');
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'kind', 'source_reference']);
        });
        DB::statement("ALTER TABLE imported_documents ADD CONSTRAINT imported_documents_kind_known CHECK (kind IN ('invoices', 'payments'))");
    }
};
