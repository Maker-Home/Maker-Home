<?php

/*
 * The referrals (docs/design.md REF-1, REF-3, REF-4): a person who joined with a member's referral code,
 * written once when the join is placed. A person is referred once at most. The row names the membership
 * the join opened and the code as it was used; the day it was made is the day of the referral. Where a
 * referral stands is never stored (P6): it is worked out at each read. Its settlement, written once by the
 * daily job that settles a referral, is the one fact the job decides. A record, audited, with a public id;
 * no column has a default and no foreign key acts by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and the checks that hold its rules.
     */
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('referrer_person_id')->constrained('people');
            $table->foreignId('referred_person_id')->unique()->constrained('people');
            $table->foreignId('membership_id')->constrained('memberships');
            $table->text('code');
            $table->timestampTz('settled_at', 6)->nullable();
            $table->text('settlement')->nullable();
            $table->timestampsTz(6);

            $table->index(['referrer_person_id', 'id']);
            $table->index('membership_id');
        });
        DB::statement("ALTER TABLE referrals ADD CONSTRAINT referrals_settlement_values CHECK (settlement IS NULL OR settlement IN ('rewarded', 'samePlan', 'referrerNotRenewing', 'referrerNotMember'))");
        DB::statement('ALTER TABLE referrals ADD CONSTRAINT referrals_settled_together CHECK ((settled_at IS NULL) = (settlement IS NULL))');
    }
};
