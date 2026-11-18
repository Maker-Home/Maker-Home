<?php

/*
 * Event walk-in codes (docs/design.md EVT-40): `event_walk_in_codes`, a record, one row for each code an
 * instructor's press makes. A code names its class, who made it, the fingerprint of its secret and when it
 * runs out. The secret itself is never stored. Where a code stands is worked out each time, never stored.
 *
 * A purchase of seats and a registration each gain `event_walk_in_code_id`, the code it was made with:
 * null for one made without a code. A registration that a purchase made names its code through its
 * purchase. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of codes, and the two columns that name one.
     */
    public function up(): void
    {
        Schema::create('event_walk_in_codes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('made_by_person_id')->constrained('people');
            $table->text('secret_fingerprint')->unique();
            $table->timestampTz('expires_at', 6);
            $table->timestampsTz(6);

            $table->index(['event_id', 'made_by_person_id']);
            $table->index('made_by_person_id');
        });
        Schema::table('event_purchases', function (Blueprint $table): void {
            $table->foreignId('event_walk_in_code_id')->nullable()->constrained('event_walk_in_codes');
            $table->index('event_walk_in_code_id');
        });
        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->foreignId('event_walk_in_code_id')->nullable()->constrained('event_walk_in_codes');
            $table->index('event_walk_in_code_id');
        });
    }
};
