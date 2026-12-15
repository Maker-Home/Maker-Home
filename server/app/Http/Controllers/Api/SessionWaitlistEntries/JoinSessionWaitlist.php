<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionWaitlistEntries;

use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Requests\SessionWaitlistEntries\JoinSessionWaitlistRequest;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\Permissions\RecordPermissions;
use App\Services\Registrations\WaitlistResources;
use App\Services\Registrations\Waitlists;
use App\Services\Sessions\ProgramAudiences;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;

/**
 * Join a session's waitlist (docs/design.md EVT-31): a person signed in, or a caller nobody signed in who
 * sends the address the place's messages go to. It refuses as registering does for the session, the
 * audience and a person registered already, and while seats are left, `sessionNotFull`. A place not ended
 * for the same person or address there is answered as it stands, so the answer is the same whatever is on
 * file; a caller nobody signed in is given the first fields alone. It makes no person, no purchase and no
 * invoice. The email typed is counted under the one count every message to a typed address shares.
 *
 * The session is judged first, as its read judges it: a caller who does not read every session is refused a
 * draft or a private session naming `events.session.view`, and one who
 * reads every session is answered that a draft or a private session is not found, since it has no waitlist.
 */
final readonly class JoinSessionWaitlist
{
    /**
     * @param  Waitlists  $waitlists  Joins it.
     * @param  WaitlistResources  $resources  The answer.
     * @param  PersonRepository  $people  The person signed in.
     * @param  TargetLimit  $targets  Counts the email typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  ProgramAudiences  $audiences  Whether the caller reads every session, as the session's read asks it.
     */
    public function __construct(
        private Waitlists $waitlists,
        private WaitlistResources $resources,
        private PersonRepository $people,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private ProgramAudiences $audiences,
    ) {}

    /**
     * Join it.
     *
     * @param  JoinSessionWaitlistRequest  $request  The seats, and the address of a caller nobody signed in.
     * @param  Session  $sessionId  The session the path names.
     * @return WaitlistEntry|Refusal A refusal: `permissionMissing` naming `events.session.view` for a draft or
     *                               a private session, to a caller who does not read every session, and
     *                               `notFound` for it to one who does; `invalidArgument` for
     *                               an address sent by a person signed in, or none sent by a caller nobody
     *                               signed in; `overLimit` past the count of the email typed or the places
     *                               one address holds there; what joining refuses.
     */
    public function __invoke(JoinSessionWaitlistRequest $request, Session $sessionId): WaitlistEntry|Refusal
    {
        if ($sessionId->published_at === null || $sessionId->private) {
            return $this->audiences->readsEverySession(Caller::of($request)) ? StandardRefusals::notFound() : RecordPermissions::notPermitted($request, Permission::EventsSessionView);
        }
        $signedIn = Caller::of($request)->signedInPersonId();
        $person = $signedIn === null ? null : $this->people->find($signedIn->value);
        $email = $request->email();
        if ($person !== null && $email !== null) {
            return StandardRefusals::invalidArgument(['email' => 'This is on record already, so it is not sent when signed in.'], 'A signed-in caller sends no address.');
        }
        if ($person === null && $email === null) {
            return StandardRefusals::invalidArgument(['email' => 'An email address is needed, for the messages about your place.'], 'A caller nobody signed in sends the address.');
        }
        if ($email !== null) {
            $over = $this->targets->countTarget(RateLimitClass::PublicWriting, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over->refusal;
            }
        }
        $joined = $this->waitlists->join($sessionId, $person, $email, $request->quantity(), AddressDetails::of($request)->callerAddress(), $request->pricingLevelId());

        return $joined instanceof Refusal ? $joined : $this->resources->of([$joined], $person !== null)[0];
    }
}
