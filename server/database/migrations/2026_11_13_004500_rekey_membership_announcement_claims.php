<?php

/*
 * Gives the once-only claims on a membership's announcements that were made before claims were keyed by
 * what a change follows from the key the announcing job now makes (MEM-6, `docs/reference/pluginsAndHooks.md`).
 *
 * The migration that brought those keys in kept each older claim under its day (`day:<day>`), which no
 * claim the job makes now matches, so the first run after it would announce every past grace, lapse,
 * pause, resumption and end again. Each such claim is given its key from the membership's own facts: the
 * membership for an end, the paid-through day its day followed for grace and a lapse, and the first day
 * of the pause that covers its day, or that ends at it for a resumption. It runs here and not as a
 * deferred step, so no run of the job falls between the upgrade and the new keys; the table is small. A
 * claim the facts no longer explain is left as it is.
 */

declare(strict_types=1);

use App\Services\Memberships\MembershipAnnouncements;
use Illuminate\Database\Migrations\Migration;
use Psr\Log\LoggerInterface;

return new class extends Migration
{
    /**
     * Give the old claims their new keys.
     */
    public function up(): void
    {
        $rekeyed = app(MembershipAnnouncements::class)->rekeyOldClaims();
        app(LoggerInterface::class)->info('Membership announcement claims given their new keys', ['rekeyed' => $rekeyed]);
    }
};
