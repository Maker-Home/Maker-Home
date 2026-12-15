<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use App\Services\Permissions\RecordPermissions;
use App\Services\Registrations\WalkInCodeResources;
use App\Services\Registrations\WalkInCodes;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Add a walk-in: make a walk-in code for a session one teaches (docs/design.md EVT-40), good for one
 * registration until it runs out, a person and the people they register with them, which a person at
 * the door scans to register and pay on their own phone. The
 * answer carries the code's secret, this once. A new press ends the caller's earlier code for the session
 * that nobody used.
 */
final readonly class CreateWalkInCode
{
    /**
     * @param  WalkInCodes  $codes  Makes the code.
     * @param  WalkInCodeResources  $resources  The answer.
     * @param  PersonRepository  $people  Who presses.
     */
    public function __construct(
        private WalkInCodes $codes,
        private WalkInCodeResources $resources,
        private PersonRepository $people,
    ) {}

    /**
     * Make it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  Session  $sessionId  The session the path names.
     * @return WalkInCode|Refusal A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                            `permissionMissing` for a person taken off the session
     *                            meanwhile; `sessionCanceled`; `registrationNotHere` for a session that
     *                            is private or not registered for here; `attendanceSubmitted`.
     */
    public function __invoke(Request $request, Session $sessionId): WalkInCode|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $made = $this->codes->make($sessionId, $by);
        if ($made instanceof Refusal && $made->code === RefusalCode::PermissionMissing && $made->permission === Permission::EventsWalkInCodeMineCreate) {
            // A person taken off the session since the permission step: refused at the records, and counted as that step counts it.
            return RecordPermissions::notPermitted($request, Permission::EventsWalkInCodeMineCreate);
        }

        return $made instanceof Refusal ? $made : $this->resources->one($made->code, $made->secret);
    }
}
