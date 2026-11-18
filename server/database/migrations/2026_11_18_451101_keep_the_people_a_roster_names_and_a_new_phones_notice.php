<?php

/*
 * Two facts a check-in by a scanned code needs (docs/design.md API-4, SEC-10, EVT-9, ACC-26).
 *
 * A kept answer to an idempotency key names, beside the people whose records it held, the people it
 * named by a rule of their part, as a class's roster names its people to an instructor: each with the
 * rule and the record it asks about. A repeat is answered with the kept answer only while that rule still
 * gives the caller each of them. The kept answers of checkInRegistration named nobody, so they are
 * forgotten, and a repeat of one is answered afresh.
 *
 * The use of a badge's enrollment keeps whether the notice of a new phone is still owed: a check-in at a
 * class may take a phone's first code, and the member is still told of the new phone at their next
 * badge-in at a reader. A use kept before this was told it already.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operation whose kept answers named nobody. */
    private const string KEPT_ANSWERS = 'checkInRegistration';

    /**
     * Add the two columns, and forget the kept answers that named nobody.
     */
    public function up(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->text('answered_reaches')->nullable();
        });
        Schema::table('badge_enrollment_uses', function (Blueprint $table): void {
            $table->boolean('new_phone_notice_owed')->default(false);
        });
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
