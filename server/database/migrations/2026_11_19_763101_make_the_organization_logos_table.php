<?php

/*
 * The organization's logo (docs/design.md OPS-9, SEC-17): `organization_logos`, the record the one logo
 * belongs to in the stored files, with the width and height its header gave when it was kept. There is at
 * most one; a logo set in place of another may stand beside it until the earlier one is removed in the
 * same change, so the count is not held by a constraint but by the named lock every change takes. Like
 * every record table, none has a default but its key and public id.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('organization_logos', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->integer('width');
            $table->integer('height');
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE organization_logos ADD CONSTRAINT organization_logos_size_above_nothing CHECK (width > 0 AND height > 0)');
    }
};
