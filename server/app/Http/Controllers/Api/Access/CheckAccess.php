<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Contracts\Authorizer;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Access\CheckAccessRequest;
use App\Http\Resources\Access\AccessCheckResult;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessCheck;
use App\Support\Api\Caller;
use App\Support\Api\FailedResponse;
use App\Support\Api\InputRecords;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * Check a scanned credential, or ask about a credential or a person, and record the check (ACC-8, ACC-13,
 * ACC-14, API-11, SEC-7): one request with one credential or one person, answered with one flat answer whose
 * `allowed` a door's or a machine's latch follows.
 *
 * With `start` a credential was scanned and the caller acts on the answer; with `ask` the same decision is
 * made and recorded and nothing else happens: no tool session, no claim of a code, no hook. An ask names a
 * person or a credential, and a tool or an area, or for a credential none; hardware names no place and asks
 * where it is located. A person named is answered only to a caller who may see the person's account fields
 * and their age fields (SEC-10), and otherwise as an id that names nobody; a place named only where the
 * caller's holding of the check reaches it. Every decision is answered 200, allowed or refused, so a caller
 * branches on one field; any other status means the caller itself has a problem. A credential that belongs to
 * nobody, a code never made, one that does not work now or one of a type the reader does not read, is
 * answered exactly as text that is no code, and is marked as a failure against the calling key's limit, past
 * which every check from that key is answered `overLimit` until the minute ends; a refusal for a person's
 * standing, their pass or their phone, a place out of service, a tool in use and a scan off is a real answer
 * and is not marked. At a tool an allowed check opens a tool session and answers its id and `seconds`, the
 * tool's time; the holder's scan again at the same reader ends it, answered not allowed as `sessionEnded`
 * with the session's id, or on a tool that runs on only extends it (ACC-9); a tool with another open session
 * is refused `inUse`. Elsewhere `sessionId` is empty and `seconds` is 0, and the caller holds its latch for
 * the time in its own settings. The credential is a secret, never logged, kept or repeated back, and the
 * record keeps who asked, the person if known, the answer and the reason. A key tied to hardware whose type
 * states plain HTTP is given the bare answer, for a start and for an ask: whether it was allowed and nothing
 * else (SEC-68).
 */
final readonly class CheckAccess
{
    /** The classes of a person's fields an answer about them can tell. */
    private const array CLASSES_A_RESULT_TELLS = [VisibilityClass::Account, VisibilityClass::Private];

    /**
     * @param  AccessCheck  $check  The check.
     * @param  Authorizer  $permissions  Whether the caller reaches the place, and sees the person.
     */
    public function __construct(
        private AccessCheck $check,
        private Authorizer $permissions,
    ) {}

    /**
     * @return AccessCheckResult|Refusal The answer, for an unlock whether the caller's own place is kept
     *                                   unlocked and until when, and any caller but hardware with a latch
     *                                   at a place answered locked; a refusal with code `noCredential` for a key revoked
     *                                   while a start was deciding, as its next call is answered; or one
     *                                   with code `unknownReference` for a person or a place a start names,
     *                                   a place hardware names, a place not there, retired or out of the
     *                                   caller's reach, or a person not there or not seen by the caller.
     */
    public function __invoke(CheckAccessRequest $request): AccessCheckResult|Refusal
    {
        $caller = Caller::of($request);
        if ($request->action() === AccessAction::Unlock) {
            // The line in the access record proves the server told that reader to hold, so it holds on this answer alone.
            return AccessCheckResult::unlock($this->check->unlock($caller->integrationKeyId));
        }
        $credential = $request->credential();
        if ($request->action() === AccessAction::Start) {
            if ($credential === null) {
                return new Refusal(RefusalCode::UnknownReference, 'Only a scanned code can open a door or start a machine.', 'A start is made with a credential; personId is sent with ask alone.', ['personId' => 'A start names no person.']);
            }
            if ($request->toolId() !== null || $request->areaId() !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'A scanned code opens where it is scanned.', 'A start asks where its hardware is located; toolId and areaId are sent with ask alone.', [$request->toolId() !== null ? 'toolId' : 'areaId' => 'A start names no place.']);
            }
            $outcome = $this->check->start($credential, $caller->integrationKeyId);
        } else {
            // Hardware asks at its own location, so a place it names is refused before the place is looked up.
            $named = $request->toolId() !== null ? 'toolId' : ($request->areaId() !== null ? 'areaId' : null);
            $byHardware = $named === null ? null : $this->check->refusalOfPlaceNamedBy($caller->integrationKeyId, $named);
            if ($byHardware !== null) {
                return $byHardware;
            }
            $place = $this->place($request, $caller);
            if ($place instanceof Refusal) {
                return $place;
            }
            $person = null;
            if ($request->personId() !== null) {
                $person = InputRecords::of($request)->one('personId', Person::class);
                if ($person === null || ! $this->seesWhatAResultTells($caller, $person->publicId())) {
                    return ResolveInputIds::unknown('personId');
                }
            }
            $outcome = $this->check->ask($credential, $person, $place, $caller->integrationKeyId);
        }
        if ($outcome instanceof Refusal) {
            return $outcome;
        }
        if ($outcome->result->reason() === AccessReason::CredentialUnknown) {
            FailedResponse::mark($request);
        }

        // A legacy reader's answer crosses the building's network in the clear, so it carries nothing of the person (SEC-68).
        if ($outcome->hardwareType?->plainHttp() === true) {
            return AccessCheckResult::bare($outcome);
        }

        return AccessCheckResult::of($outcome);
    }

    /**
     * Whether the caller sees every class of a person's fields that an answer about them can tell: the
     * account, for the standing and the plan, and the age, for "Not old enough" and "Birth date needed"
     * (SEC-10).
     */
    private function seesWhatAResultTells(Caller $caller, PublicId $personId): bool
    {
        $visible = $this->permissions->visibleClasses($caller, $personId);
        foreach (self::CLASSES_A_RESULT_TELLS as $class) {
            if (! in_array($class, $visible, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The tool or the area an ask names, not retired and within the caller's reach of the check; null
     * for none.
     *
     * @return Tool|Area|Refusal|null A refusal with code `unknownReference` for a place not there, retired or out of reach.
     */
    private function place(CheckAccessRequest $request, Caller $caller): Tool|Area|Refusal|null
    {
        $toolId = $request->toolId();
        $areaId = $request->areaId();
        if ($toolId === null && $areaId === null) {
            return null;
        }
        $found = InputRecords::of($request);
        $place = $toolId !== null ? $found->one('toolId', Tool::class) : $found->one('areaId', Area::class);
        if ($place === null || $place->retired_at !== null || $this->permissions->checkRecord($caller, Permission::AccessAccessCheck, $place) !== true) {
            return $toolId !== null
                ? new Refusal(RefusalCode::UnknownReference, 'That tool could not be found.', 'toolId names no tool in use that the caller reaches.', ['toolId' => 'No tool with this id could be found.'])
                : new Refusal(RefusalCode::UnknownReference, 'That area could not be found.', 'areaId names no area in use that the caller reaches.', ['areaId' => 'No area with this id could be found.']);
        }

        return $place;
    }
}
