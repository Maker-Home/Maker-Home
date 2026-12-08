<?php

/*
 * An admin's note on a person (docs/design.md ADM-2): one free-text note for each person, read and written only
 * with its own permissions, and never shown to the person. A record, audited, with a public id; one row for a
 * person at most; no column has a default and no foreign key acts by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('person_notes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->text('text');
            $table->timestampsTz(6);
        });
    }
};
