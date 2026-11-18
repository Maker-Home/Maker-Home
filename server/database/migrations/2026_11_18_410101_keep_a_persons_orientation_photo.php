<?php

/*
 * A person's orientation photo (docs/design.md MEM-13, MEM-18): `person_orientation_photos` is the record
 * the picture taken at orientation belongs to in the stored files, one for a person. Like every record
 * table, it has no default but its key and public id, and its reference acts on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the table of orientation photos.
     */
    public function up(): void
    {
        Schema::create('person_orientation_photos', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->timestampsTz(6);
        });
    }
};
