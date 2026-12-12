<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Resources\NoShows\RegistrationBlock;
use App\Models\NoShows\RegistrationBlock as RegistrationBlockRecord;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Services\NoShows\RegistrationBlockResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Approve a block from registering that waits (docs/design.md EVT-21): it runs from now for the days its
 * no-show's step gives, to the start of the organization's day that many days on, and the person is told
 * until which day. The registrations they hold stay theirs. A block whose no-show was excused or checked in
 * since is withdrawn first, and refused as decided. An integration key given the permission does it too, and
 * the block records the key as who decided it (API-22); until the migration that keeps it has run, a key is
 * refused as unavailable.
 */
final readonly class ApproveRegistrationBlock
{
    /**
     * @param  RegistrationBlockDecisions  $decisions  Approves it.
     * @param  RegistrationBlockResources  $resources  The answer.
     * @param  DecidingAdmin  $admin  Who approves it.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     */
    public function __construct(
        private RegistrationBlockDecisions $decisions,
        private RegistrationBlockResources $resources,
        private DecidingAdmin $admin,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Approve it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  RegistrationBlockRecord  $registrationBlockId  The block the path names.
     * @return RegistrationBlock|Refusal A refusal: `registrationBlockDecided` for one no longer waiting; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(Request $request, RegistrationBlockRecord $registrationBlockId): RegistrationBlock|Refusal
    {
        $by = $this->admin->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'approve blocks from registering', ['registration_blocks.decided_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $approved = $this->decisions->approve($registrationBlockId, $by);

        return $approved instanceof Refusal ? $approved : $this->resources->of([$approved])[0];
    }
}
