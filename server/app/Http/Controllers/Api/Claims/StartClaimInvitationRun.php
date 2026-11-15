<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Claims;

use App\Http\Requests\Claims\StartClaimInvitationRunRequest;
use App\Http\Resources\Claims\ClaimInvitationRun;
use App\Services\Claims\ClaimInvitations;

/**
 * Start a run of invitations to claim (docs/design.md MIG-4, W-72): to those nobody has invited, those
 * whose link ran out, or either, in order of need, members in good standing first, up to the most asked
 * and never past the setting's most. A person with no address on file, who may not sign in, or not seen
 * for longer than the setting is held back and counted. A dry run, the default, counts and sends
 * nothing. The invitations are written and their jobs pushed in the operation's transaction, and the
 * workers send them after it answers, so the answer is 202.
 */
final readonly class StartClaimInvitationRun
{
    /**
     * @param  ClaimInvitations  $invitations  Runs it.
     */
    public function __construct(private ClaimInvitations $invitations) {}

    /**
     * Run it.
     *
     * @param  StartClaimInvitationRunRequest  $request  Whom, how many, and whether only to count.
     */
    public function __invoke(StartClaimInvitationRunRequest $request): ClaimInvitationRun
    {
        return ClaimInvitationRun::of($this->invitations->run($request->whom(), $request->most(), $request->dryRun()));
    }
}
