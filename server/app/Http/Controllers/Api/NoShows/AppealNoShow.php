<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\AppealNoShowRequest;
use App\Http\Resources\NoShows\NoShowAppeal;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\NoShows\NoShowAppealResources;
use App\Services\NoShows\NoShowAppeals;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Appeal a no-show (docs/design.md EVT-22), with the person's words: the person whose registration it is,
 * their guardian, or the token of the link the no-show's notice carries, which the appeal spends. A no-show
 * is appealed once, while it counts and appeals of it are open; the appeal waits for an admin and lifts
 * nothing meanwhile. A registration the caller may not reach is refused exactly as an id that names
 * nothing is refused them (SEC-10). A caller with no person, a key alone, appeals nothing. The answer is the appeal.
 */
final readonly class AppealNoShow
{
    /**
     * @param  NoShowAppeals  $appeals  Makes it.
     * @param  NoShowAppealResources  $resources  The answer.
     */
    public function __construct(
        private NoShowAppeals $appeals,
        private NoShowAppealResources $resources,
    ) {}

    /**
     * Appeal it.
     *
     * @param  AppealNoShowRequest  $request  Why, and the caller.
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     * @return NoShowAppeal|Refusal A refusal with code `notANoShow` for a registration that is not a no-show,
     *                              `appealClosed` for one appealed already, one that no longer counts and one
     *                              whose appeals closed, and `unavailable` while appeals cannot be kept yet.
     */
    public function __invoke(AppealNoShowRequest $request, RegistrationRecord $eventRegistrationId): NoShowAppeal|Refusal
    {
        if (Caller::of($request)->personId === null) {
            return StandardRefusals::noCredential();
        }
        $appealed = $this->appeals->appeal($eventRegistrationId, $request->reason());

        return $appealed instanceof Refusal ? $appealed : $this->resources->of($appealed);
    }
}
