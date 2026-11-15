<?php

/*
 * A choice of a notification no longer stores whether it is wanted (docs/design.md NTF-3). It follows
 * from the channels chosen: a choice with no channel is a notification switched off, and one with a
 * channel is wanted. The column said nothing the channels did not, and its check held one direction
 * only, so a row could say wanted with no channel. Dropping it drops that check with it. Whether a choice
 * is wanted is derived when asked, in the model.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the column, and the check that named it.
     */
    public function up(): void
    {
        Schema::table('notification_preferences', static function (Blueprint $table): void {
            $table->dropColumn('wanted');
        });
    }
};
