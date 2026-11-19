<?php

/*
 * The person an emailed signature request is sent to (docs/design.md AGR-6, SEC-32): `signature_requests`
 * gains `sent_to_person_id`, the person whose address the link went to, the person waiting or a parent or
 * guardian on record of a person under 18, which the link's token names. It is null for a code, and for an
 * email to an address the sender typed, which belongs to nobody on record. No foreign key acts (R51).
 *
 * Two checks hold an email's request: it names the address it went to, and it names a person exactly where
 * the address was not typed.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and the checks.
     */
    public function up(): void
    {
        Schema::table('signature_requests', function (Blueprint $table): void {
            $table->foreignId('sent_to_person_id')->nullable()->constrained('people');
            $table->index('sent_to_person_id');
        });
        DB::statement("ALTER TABLE signature_requests ADD CONSTRAINT signature_requests_email_has_address CHECK (delivery <> 'email' OR sent_to_address IS NOT NULL)");
        DB::statement("ALTER TABLE signature_requests ADD CONSTRAINT signature_requests_email_names_person_unless_typed CHECK (delivery <> 'email' OR (sent_to_person_id IS NULL) = address_typed)");
    }
};
