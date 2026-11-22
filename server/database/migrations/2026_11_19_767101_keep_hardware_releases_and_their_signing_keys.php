<?php

/*
 * Hardware updates its software from the server (docs/design.md HW-15). Three changes:
 *
 * - `hardware_releases`, a record: a program for one type of hardware at one version, kept as a stored file,
 *   with who uploaded it and when. It is never changed once made. `comparable_version` is its version as the
 *   reader orders versions, so the database holds one release of a type at each version, 0.4 and 0.4.0 being
 *   one. No foreign key acts (R51).
 * - `hardware_release_keys`, a working table: one row for each type of hardware that takes releases, holding
 *   the 32-byte seed of the Ed25519 pair its releases are signed with, sealed by the keyring. No row is
 *   written here: `mh hardware make-release-key` makes each.
 * - The order on a piece of hardware: the release it is told to run, when and by whom it was told, the
 *   version it goes back from, and the text of the last fault it reported about the update. All null while
 *   it was never ordered. Who ordered is a person or an integration key that called alone, never both.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables and add the order's columns.
     */
    public function up(): void
    {
        Schema::create('hardware_releases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('hardware_type');
            $table->text('version');
            $table->text('comparable_version');
            $table->foreignId('uploaded_by_person_id')->nullable()->constrained('people');
            $table->foreignId('uploaded_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampsTz(6);
            $table->unique(['hardware_type', 'comparable_version']);
            $table->index('uploaded_by_person_id');
        });
        DB::statement("ALTER TABLE hardware_releases ADD CONSTRAINT hardware_releases_version_numbered CHECK (version ~ '^[0-9]+(\\.[0-9]+)*$' AND length(version) <= 32)");
        DB::statement('ALTER TABLE hardware_releases ADD CONSTRAINT hardware_releases_one_uploaded_by CHECK (uploaded_by_person_id IS NULL OR uploaded_by_integration_key_id IS NULL)');

        Schema::create('hardware_release_keys', function (Blueprint $table): void {
            $table->text('hardware_type')->primary();
            $table->text('encrypted_seed');
        });

        Schema::table('hardware', function (Blueprint $hardware): void {
            $hardware->foreignId('release_id')->nullable()->constrained('hardware_releases');
            $hardware->timestampTz('release_ordered_at', 6)->nullable();
            $hardware->foreignId('release_ordered_by_person_id')->nullable()->constrained('people');
            $hardware->foreignId('release_ordered_by_integration_key_id')->nullable()->constrained('integration_keys');
            $hardware->text('release_back_from')->nullable();
            $hardware->text('release_fault')->nullable();
            $hardware->index('release_id');
            $hardware->index('release_ordered_by_person_id');
        });
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_release_ordered_whole CHECK ((release_id IS NULL) = (release_ordered_at IS NULL))');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_release_one_ordered_by CHECK (release_ordered_by_person_id IS NULL OR release_ordered_by_integration_key_id IS NULL)');
    }
};
