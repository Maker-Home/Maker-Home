<?php

/*
 * Signature requests (docs/design.md AGR-6): `signature_requests`, a record, one row for each ask that a
 * person waiting at a class's check-in sign the event's waiver on their own phone. A request names the
 * waiting check-in, how it reaches the person (`code`, shown on the instructor's card, or `email`), who
 * made it, the fingerprint of a code's secret, the address an email went to and whether it was typed, and
 * when it runs out. A code's secret itself is never stored; an email's link keeps its own. Where a request
 * stands is worked out each time, never stored.
 *
 * A signature gains `signature_request_id`, the request it was given through: null for one given any
 * other way. It also gains `signed_by_guardian_not_on_record`: true for a signature of a person under 18
 * that a parent or guardian gave through a request at the door in the name they typed, with no guardian
 * on record named; false for every other, those before it included. No column has a default and no
 * foreign key acts (R51): the new boolean is added with false for the rows there, and its default is then
 * dropped.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of requests, and the column of a signature that names one.
     */
    public function up(): void
    {
        Schema::create('signature_requests', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_check_in_id')->constrained('event_check_ins');
            $table->text('delivery');
            $table->foreignId('made_by_person_id')->constrained('people');
            $table->text('secret_fingerprint')->nullable()->unique();
            $table->text('sent_to_address')->nullable();
            $table->boolean('address_typed');
            $table->timestampTz('expires_at', 6);
            $table->timestampsTz(6);

            $table->index(['event_check_in_id', 'delivery']);
            $table->index('made_by_person_id');
        });
        DB::statement("ALTER TABLE signature_requests ADD CONSTRAINT signature_requests_delivery_known CHECK (delivery IN ('code', 'email'))");
        DB::statement("ALTER TABLE signature_requests ADD CONSTRAINT signature_requests_code_has_secret CHECK ((delivery = 'code') = (secret_fingerprint IS NOT NULL))");
        Schema::table('agreement_signatures', function (Blueprint $table): void {
            $table->foreignId('signature_request_id')->nullable()->constrained('signature_requests');
            $table->index('signature_request_id');
            $table->boolean('signed_by_guardian_not_on_record')->default(false);
        });
        DB::statement('ALTER TABLE agreement_signatures ALTER COLUMN signed_by_guardian_not_on_record DROP DEFAULT');
    }
};
