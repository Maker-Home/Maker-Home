<?php

/*
 * The records of a person's own fields, their photo and their directory listing (docs/design.md MEM-13,
 * DIR-1, DIR-4).
 *
 * A field the organization defines (`profile_fields`) is named by a key an admin chooses, with its name,
 * the visibility class a value of it is seen in, whether a member may show their value in the directory,
 * and when it was retired. A person's value of a field (`profile_field_values`) is one text, with whether
 * they chose to show it in the directory; a person has at most one value of a field. A photo
 * (`person_photos`) is the record a person's one picture belongs to in the stored files. A listing
 * (`directory_listings`) holds a person's choices for the directory: listed, and whether the photo, the
 * email address and the certifications show. Whether a listing shows now is derived from the choices and
 * the person's standing, never stored.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the four tables.
     */
    public function up(): void
    {
        Schema::create('profile_fields', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('key')->unique();
            $table->text('name');
            $table->text('visibility');
            $table->boolean('in_directory');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);
        });

        Schema::create('profile_field_values', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('profile_field_id')->constrained('profile_fields');
            $table->foreignId('person_id')->constrained('people');
            $table->text('value');
            $table->boolean('shown_in_directory');
            $table->timestampsTz(6);

            $table->unique(['person_id', 'profile_field_id']);
            $table->index('profile_field_id');
        });

        Schema::create('person_photos', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->timestampsTz(6);
        });

        Schema::create('directory_listings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->boolean('listed');
            $table->boolean('show_photo');
            $table->boolean('show_email');
            $table->boolean('show_certifications');
            $table->timestampsTz(6);
        });
    }
};
