<?php

/*
 * The blocked addresses (docs/design.md SEC-7, SEC-29): an address or a range that a person with the
 * permission blocked, with the reason and an optional end. A record, audited, with a public id. The
 * range is kept in its canonical text, the network and its length, and matched in code. The person who
 * made the block is kept by their public id, as the audit trail names an actor. Lifting a block ends it
 * now, so the row stays beside its audit entries.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('blocked_addresses', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('range');
            $table->text('reason');
            $table->text('blocked_by_person');
            $table->timestampTz('ends_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('ends_at');
        });
    }
};
