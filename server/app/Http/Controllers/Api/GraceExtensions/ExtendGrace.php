<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\GraceExtensions;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\GraceExtensions\ExtendGraceRequest;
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

/**
 * Extend the grace of one membership to a day, with a reason (docs/design.md PAY-26, MEM-6): an admin
 * working a case of a failed payment gives the member more time, while the membership stands in grace and
 * for the term then unpaid, to no more than a setting's days from today. The membership stands in grace through
 * the later of the day and its plan's own grace, and lapses the day after, with access and the final
 * notice following its standing. Nothing is charged and nothing is owed by it. Extending it again adds a
 * newer extension, which answers from then on; the same day and reason again is answered as it stands.
 * Nobody extends the grace of a membership that covers them, and a key is refused its maker's.
 *
 * An integration key given the permission extends one as an admin does (API-22), and the extension names
 * the key.
 */
final readonly class ExtendGrace
{
    /**
     * @param  GraceExtensionWriter  $writer  Extends it.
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
     * Extend it.
     *
     * @param  ExtendGraceRequest  $request  The last day of grace and the reason.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal The membership as it now stands. A refusal with code `invalidArgument` naming
     *                            `until` for a day before today or past the longest day allowed, `notInGrace` for a membership pending, in good standing or lapsed, `membershipEnded` for a membership that
     *                            has ended, `ownRecord` for one that covers the caller or the maker of the
     *                            key that calls, `unavailable` while the update that keeps it has not run, and `noCredential` for a caller who is neither a person on
     *                            file nor a key.
     */
    public function __invoke(ExtendGraceRequest $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'extend grace', ['grace_extensions.extended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        if (! $this->table->isThere()) {
            return new Refusal(RefusalCode::Unavailable, "You can't extend grace until the update finishes.", 'The migration that adds grace_extensions has not run.');
        }
        $extended = $this->writer->extend($membershipId, $by, $request->until(), $request->reason());
        if ($extended instanceof Refusal) {
            return $extended;
        }

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
