<?php

/*
 * The device a badge's enrollment is for (docs/design.md ACC-26): a client's stable id of the device it
 * enrolls for, of its own choosing, 1 to 100 letters, digits, `_` and `-`, or nothing where the client
 * named none. Where the person already has a live enrollment under the same device id, enrolling revokes
 * it, so the person's enrollments are read by the person and the device id together.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its index.
     */
    public function up(): void
    {
        Schema::table('badge_enrollments', function (Blueprint $table): void {
            $table->text('device_id')->nullable();

            $table->index(['person_id', 'device_id']);
        });
        DB::statement("ALTER TABLE badge_enrollments ADD CONSTRAINT badge_enrollments_device_id_shape CHECK (device_id ~ '^[A-Za-z0-9_-]{1,100}$')");
    }
};
