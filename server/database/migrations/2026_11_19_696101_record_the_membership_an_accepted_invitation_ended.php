<?php

/*
 * The membership of their own that accepting an invitation to take a place on another payer's plan ended
 * (docs/design.md MEM-2, PAY-38): `membership_invitations` gains `ended_membership_id`, null on every row on
 * file and on an accept that ended nothing. What the accept gave back is read from the ledger. No foreign key
 * acts. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column, indexed.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('membership_invitations', 'ended_membership_id')) {
            Schema::table('membership_invitations', function (Blueprint $table): void {
                $table->foreignId('ended_membership_id')->nullable()->constrained('memberships');
                $table->index('ended_membership_id');
            });
        }
    }
};
