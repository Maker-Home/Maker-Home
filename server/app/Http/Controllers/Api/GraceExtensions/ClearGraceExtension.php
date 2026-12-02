<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\GraceExtensions;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\GraceExtensionsTable;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Clear an admin's extension of the grace of one membership (docs/design.md PAY-26, MEM-6): its plan's
 * own grace stands again from today, so a membership past it lapses today. The days before read as they
 * did. A membership whose grace was not extended is refused. Nobody clears the extension of a membership
 * that covers them, and a key is refused its maker's.
 *
 * An integration key given the permission clears one as an admin does (API-22), and the clearing names
 * the key.
 */
final readonly class ClearGraceExtension
{
    /**
     * @param  GraceExtensionWriter  $writer  Clears it.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether an extension keeps the key yet.
     * @param  GraceExtensionsTable  $table  Whether the extensions are kept yet.
     */
    public function __construct(
        private GraceExtensionWriter $writer,
        private MembershipService $views,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private GraceExtensionsTable $table,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The caller.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal The membership as it now stands. A refusal with code `noGraceExtension`
     *                            where its grace was not extended, `membershipEnded` for a membership that
     *                            has ended, `ownRecord` for one that covers the caller or the maker of the
     *                            key that calls, `unavailable` while the update that keeps it has not run, and `noCredential` for a caller who is neither a person on
     *                            file nor a key.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'clear grace extensions', ['grace_extensions.extended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        if (! $this->table->isThere()) {
            return new Refusal(RefusalCode::Unavailable, "You can't clear grace extensions until the update finishes.", 'The migration that adds grace_extensions has not run.');
        }
        $cleared = $this->writer->clear($membershipId, $by);
        if ($cleared instanceof Refusal) {
            return $cleared;
        }

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
