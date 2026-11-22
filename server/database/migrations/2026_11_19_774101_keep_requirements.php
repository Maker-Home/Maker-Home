<?php

/*
 * What a person must have before something is theirs (docs/design.md CERT-15): `requirements`, one row for each
 * requirement, at its place in its holder's list, from 1. A holder is a certification, before it is granted, or
 * an area, before it is entered: each row names exactly one. A requirement is of one of three types: an agreement
 * signed (`agreement`, naming the document), an ID check on record (`identityCheck`), or a credential
 * (`credential`, saying whether an access card, a badge or either meets it). A holder names each agreement once,
 * and asks an ID check and a credential once each. Whether a person meets a requirement is worked out from their
 * records and never kept. The table is a record, audited as a change of its holder, with a public id; no column
 * has a default and no reference acts by itself (R51). No row names a person, so a merge touches none. Nothing
 * there requires anything.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The column of each type of holder, by the name its constraints carry; each row names exactly one. */
    private const array HOLDERS = ['certification' => 'certification_id', 'area' => 'area_id'];

    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('requirements', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('certification_id')->nullable()->constrained('certifications');
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->smallInteger('position');
            $table->text('type');
            $table->foreignId('document_id')->nullable()->constrained('documents');
            $table->text('accepts')->nullable();
            $table->timestampsTz(6);

            $table->index('document_id');
        });
        DB::statement('ALTER TABLE requirements ADD CONSTRAINT requirements_one_holder CHECK (num_nonnulls(certification_id, area_id) = 1)');
        DB::statement('ALTER TABLE requirements ADD CONSTRAINT requirements_position_from_one CHECK (position >= 1)');
        DB::statement("ALTER TABLE requirements ADD CONSTRAINT requirements_type CHECK (type IN ('agreement', 'identityCheck', 'credential'))");
        DB::statement("ALTER TABLE requirements ADD CONSTRAINT requirements_accepts CHECK (accepts IN ('accessCard', 'badge', 'either'))");
        DB::statement("ALTER TABLE requirements ADD CONSTRAINT requirements_document_of_an_agreement CHECK ((document_id IS NOT NULL) = (type = 'agreement'))");
        DB::statement("ALTER TABLE requirements ADD CONSTRAINT requirements_accepts_of_a_credential CHECK ((accepts IS NOT NULL) = (type = 'credential'))");
        foreach (self::HOLDERS as $name => $column) {
            // A row of the other holder has this column null, which no unique constraint or index counts.
            DB::statement("ALTER TABLE requirements ADD CONSTRAINT requirements_one_at_each_place_of_a_{$name} UNIQUE ({$column}, position) DEFERRABLE INITIALLY DEFERRED");
            DB::statement("CREATE UNIQUE INDEX requirements_each_agreement_once_for_a_{$name} ON requirements ({$column}, document_id) WHERE document_id IS NOT NULL");
            DB::statement("CREATE UNIQUE INDEX requirements_each_type_once_for_a_{$name} ON requirements ({$column}, type) WHERE type <> 'agreement'");
        }
    }
};
