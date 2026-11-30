<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Contracts\PermissionAnswer;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Access\CheckAccessRequest;
use App\Http\Resources\Access\AccessCheckAnswer;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessCheck;
use App\Support\Api\Caller;
use App\Support\Api\FailedAnswer;
use App\Support\Api\InputRecords;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * Check a scanned credential, or ask about one or about a person, and record the check (docs/design.md
 * ACC-8, ACC-13, ACC-14, API-11, SEC-7): one request with one credential or one person, answered with one
 * flat answer whose `allowed` a door's or a machine's latch follows.
 *
 * With `start` a credential was scanned and the caller acts on the answer, as below. With `ask` the same
 * decision is made and recorded and nothing else happens ({@see AccessCheck::ask()}): no session, no
 * claim of a code, no hook. An ask names a person or a credential, and a tool or an area, or for a
 * credential none; hardware names none, and asks where it is located. An ask has no permission of its
 * own: whoever may make the check may ask. A person named is answered only to a caller who may see the
 * person's account fields and their age fields (SEC-10), the classes of what an answer can tell, and is
 * otherwise answered as an id that names nobody; a place named
 * only where the caller's holding of the check reaches it. The answer names the person only as the
 * check does, by the display name on an allowed answer.
 *
 * Every decision is answered 200, allowed or refused, so a caller branches on one field; any other status
 * means the caller itself has a problem, and is answered before anything is decided. A credential that
 * belongs to nobody, a code never made or one that no longer works, is answered exactly as any text that
 * is no code. Every check is recorded with who asked, the person if known, the answer and the reason, and
 * never with what was scanned. A second scan of one credential is answered as the first, and recorded
 * again. At a tool, an allowed check opens a session and answers its id and `seconds`, the tool's time,
 * and the holder's scan again at the same reader ends it or, on a tool that runs on only, extends it
 * (ACC-9). A scan that ends it is answered not allowed, `sessionEnded`, with the session's id, since only
 * the decider's yes switches a tool on: a reader that holds that session switches its tool off, and one
 * that does not hold it leaves its tool as it is. A tool with another open session is refused `inUse`. Elsewhere `sessionId` is empty and
 * `seconds` is 0, and a caller holds its latch for the time in its own settings. The credential is a
 * secret, never logged, kept or repeated back.
 *
 * A check whose credential belongs to nobody (`credentialUnknown`: no code, a code never made or no longer
 * working, a type the reader does not read) is what a guesser gets, so its answer is marked as a failure,
 * which the rate limit step counts against the calling key's failure limit: past it, every check from that
 * key is answered `overLimit` until the minute ends, and no other key is held. A refusal for a person's
 * standing, their pass or their phone, a place out of service, a tool in use, a scan off, and every check of a key in a
 * demonstration is a real answer to a real credential and is never marked. The mark changes nothing of
 * what the decider answers.
 *
 * A key tied to hardware whose type states plain HTTP is given the bare answer, for a start and for an
 * ask, wherever it calls from: whether it was allowed and nothing else (ACC-8, SEC-68). Which answer a key
 * gets is fixed by its hardware's type, and is not chosen when it is made.
 */
final readonly class CheckAccess
{
    /** The classes of a person's fields an answer about them can tell. */
    private const array CLASSES_AN_ANSWER_TELLS = [VisibilityClass::Account, VisibilityClass::Age];

    /**
     * @param  AccessCheck  $check  The check.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches the place, and sees the person.
     */
    public function __construct(
        private AccessCheck $check,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Check it.
     *
     * @param  CheckAccessRequest  $request  The credential or the person, the action and the place.
     * @return AccessCheckAnswer|Refusal The answer; a refusal with code `noCredential` for a key revoked
     *                                   while a start was deciding, as its next call is answered; or one
     *                                   with code `unknownReference` for a person or a place a start names,
     *                                   a place hardware names, a place not there, retired or out of the
     *                                   caller's reach, or a person not there or not seen by the caller.
     */
    public function __invoke(CheckAccessRequest $request): AccessCheckAnswer|Refusal
    {
        $caller = Caller::of($request);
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
            // Hardware asks at its own location: a place it names is refused before the place is taken, so a place of
            // none is refused alike.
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
                if ($person === null || ! $this->seesWhatAnAnswerTells($caller, $person->publicId())) {
                    return ResolveInputIds::unknown('personId');
                }
            }
            $outcome = $this->check->ask($credential, $person, $place, $caller->integrationKeyId);
        }
        if ($outcome instanceof Refusal) {
            return $outcome;
        }
        if ($outcome->answer->reason() === AccessReason::CredentialUnknown) {
            FailedAnswer::mark($request);
        }

        // Decided where the answer is written, by the type of the hardware the key stands for (ACC-8, SEC-68).
        if ($outcome->hardwareType?->plainHttp() === true) {
            return AccessCheckAnswer::bare($outcome);
        }

        return AccessCheckAnswer::of($outcome);
    }

    /**
     * Whether the caller sees every class of a person's fields that an answer about them can tell: the
     * account, for the standing and the plan, and the age, for "Not old enough" and "Birth date needed"
     * (SEC-10). The one permission function decides it, as for every field given.
     *
     * @param  Caller  $caller  Who is asking.
     * @param  PublicId  $personId  The person asked about.
     */
    private function seesWhatAnAnswerTells(Caller $caller, PublicId $personId): bool
    {
        $visible = $this->permissions->visibleClasses($caller, $personId);
        foreach (self::CLASSES_AN_ANSWER_TELLS as $class) {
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
     * @param  CheckAccessRequest  $request  The input.
     * @param  Caller  $caller  Who is asking.
     * @return Tool|Area|Refusal|null A refusal with code `unknownReference` for a place not there, retired or out of reach.
     */
    private function place(CheckAccessRequest $request, Caller $caller): Tool|Area|Refusal|null
    {
        $toolId = $request->toolId();
        $areaId = $request->areaId();
        if ($toolId === null && $areaId === null) {
            return null;
        }
        // The step that resolves the input's ids found the place, so it is not looked up a second time.
        $found = InputRecords::of($request);
        $place = $toolId !== null ? $found->one('toolId', Tool::class) : $found->one('areaId', Area::class);
        if ($place === null || $place->retired_at !== null || $this->permissions->forRecord($caller, Permission::AccessAccessCheck, $place) !== true) {
            return $toolId !== null
                ? new Refusal(RefusalCode::UnknownReference, 'That tool could not be found.', 'toolId names no tool in use that the caller reaches.', ['toolId' => 'No tool with this id could be found.'])
                : new Refusal(RefusalCode::UnknownReference, 'That area could not be found.', 'areaId names no area in use that the caller reaches.', ['areaId' => 'No area with this id could be found.']);
        }

        return $place;
    }
}
