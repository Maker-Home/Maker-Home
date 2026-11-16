<?php

/*
 * Shops, tools and areas as records (docs/design.md ACC-29, ACC-12, HW-1, HW-5, R598, D109, D126).
 *
 * shops is a record: a name, and when it was retired. A shop steward's role is limited to one.
 *
 * tools and areas are records of the same build: a name, the shop each belongs to or none, and an
 * out-of-service mark, which is the reason given, the moment and the person who made it, all three set or
 * none. A tool also names the area it stands in, or none. An area is marked where it is an outside door of
 * the building. Each is retired and never deleted, since the access record names it.
 *
 * hardware gains shop_id, the shop it was added for, and tool_id or area_id, where it is located, at most
 * one of the two. Its shop is worked out: the shop of its location where it is located, and otherwise
 * the shop it was added for.
 *
 * access_records gains tool_id and area_id, where the hardware that asked was located at that check, at
 * most one of the two. Rows written before this change name neither. A row is never changed, so a later
 * move changes no row.
 *
 * Like every record table, the new ones have no default but their key and public id, and their
 * references act on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables, and give hardware and the access record their places.
     */
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['name', 'id']);
        });
        DB::statement('ALTER TABLE shops ADD CONSTRAINT shops_name_length CHECK (char_length(name) BETWEEN 1 AND 100)');

        Schema::create('areas', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->foreignId('shop_id')->nullable()->constrained('shops');
            $table->boolean('outside_door');
            $table->text('out_of_service_reason')->nullable();
            $table->timestampTz('out_of_service_since', 6)->nullable();
            $table->foreignId('out_of_service_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['name', 'id']);
            $table->index('shop_id');
        });

        Schema::create('tools', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->foreignId('shop_id')->nullable()->constrained('shops');
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->text('out_of_service_reason')->nullable();
            $table->timestampTz('out_of_service_since', 6)->nullable();
            $table->foreignId('out_of_service_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['name', 'id']);
            $table->index('shop_id');
            $table->index('area_id');
        });

        foreach (['tools', 'areas'] as $places) {
            DB::statement("ALTER TABLE {$places} ADD CONSTRAINT {$places}_name_length CHECK (char_length(name) BETWEEN 1 AND 100)");
            DB::statement("ALTER TABLE {$places} ADD CONSTRAINT {$places}_out_of_service_reason_length CHECK (out_of_service_reason IS NULL OR char_length(out_of_service_reason) BETWEEN 1 AND 200)");
            DB::statement("ALTER TABLE {$places} ADD CONSTRAINT {$places}_out_of_service_whole CHECK ((out_of_service_reason IS NULL) = (out_of_service_since IS NULL))");
        }

        Schema::table('hardware', function (Blueprint $table): void {
            $table->foreignId('shop_id')->nullable()->constrained('shops');
            $table->foreignId('tool_id')->nullable()->constrained('tools');
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->index('shop_id');
            $table->index('tool_id');
            $table->index('area_id');
        });
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_one_location CHECK (tool_id IS NULL OR area_id IS NULL)');

        Schema::table('access_records', function (Blueprint $table): void {
            $table->foreignId('tool_id')->nullable()->constrained('tools');
            $table->foreignId('area_id')->nullable()->constrained('areas');
        });
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_one_location CHECK (tool_id IS NULL OR area_id IS NULL)');
    }
};
