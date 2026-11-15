<?php

/*
 * The records of the rooms and the categories of event (docs/design.md EVT-25, EVT-29).
 *
 * A room (`rooms`) is a name an admin enters for a place events are held in, whatever the organization
 * calls it, and, once retired, the moment it was. A category of event (`event_categories`) is a name the
 * organization enters, which the calendar is filtered by, and the same moment. Neither is ever deleted,
 * since an event names one by its row; neither states a capacity, an order or a place access is
 * controlled to, since the design gives a room none of those.
 *
 * Like every record table, neither has a default but its key and public id (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables.
     */
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['name', 'id']);
        });

        Schema::create('event_categories', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['name', 'id']);
        });
    }
};
