<?php

/*
 * The claims part's table (docs/design.md MIG-4, W-72).
 *
 * An invitation (`claim_invitations`) is one sending of the link that claims a record the move brought,
 * to one person: who it is for, and, once the worker has sent it, the link it sent, or why it held the
 * invitation back. Where the person stands now (invited, link run out, claimed) is derived from the
 * link and from whether the person signs in, and is never stored. It is a record, so it has no default
 * but its key and public id, and its references act on nothing (R51).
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
        Schema::create('claim_invitations', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('sign_in_link_id')->nullable()->constrained('sign_in_links');
            $table->text('held_back')->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('sign_in_link_id');
        });
        DB::statement('ALTER TABLE claim_invitations ADD CONSTRAINT claim_invitations_sent_or_held_back CHECK (sign_in_link_id IS NULL OR held_back IS NULL)');
    }
};
