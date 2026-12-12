<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\NoShowReasonRequest;
use App\Http\Resources\NoShows\RegistrationBlock;
use App\Models\NoShows\RegistrationBlock as RegistrationBlockRecord;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Services\NoShows\RegistrationBlockResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * End a block from registering that holds now, before it runs out (docs/design.md EVT-21), with the
 * admin's words: it ends now, and the person is told they can register again. An integration key given the
 * permission does it too, and the block records the key as who ended it (API-22); until the migration that
 * keeps it has run, a key is refused as unavailable.
 */
final readonly class EndRegistrationBlock
{
    /**
     * @param  RegistrationBlockDecisions  $decisions  Ends it.
     * @param  RegistrationBlockResources  $resources  The answer.
     * @param  DecidingAdmin  $admin  Who ends it.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     */
    public function __construct(
        private RegistrationBlockDecisions $decisions,
        private RegistrationBlockResources $resources,
        private DecidingAdmin $admin,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * End it.
     *
     * @param  NoShowReasonRequest  $request  Why.
     * @param  RegistrationBlockRecord  $registrationBlockId  The block the path names.
     * @return RegistrationBlock|Refusal A refusal: `registrationBlockDecided` for one that does not hold now; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(NoShowReasonRequest $request, RegistrationBlockRecord $registrationBlockId): RegistrationBlock|Refusal
    {
        $by = $this->admin->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'end blocks from registering', ['registration_blocks.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $ended = $this->decisions->end($registrationBlockId, $by, $request->reason());

        return $ended instanceof Refusal ? $ended : $this->resources->of([$ended])[0];
    }
}
