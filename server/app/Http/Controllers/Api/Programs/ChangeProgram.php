<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\ChangeProgramRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Requests\Sessions\SessionAccessFields;
use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramResources;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionAccessPlaces;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Change a program (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): only what is sent changes, a value sent as
 * null is taken away, and the lines, where sent, replace the program's whole. Each change of a line is in
 * the audit trail like any other. Its prices, materials fee, length and seats hold for every session of it at
 * once, as its rules do; what a person paid, and a purchase already open, keep their own. What a session's
 * registrations open, where sent, replaces the program's whole, each area and tool one the caller may see
 * (EVT-34) or one already on the program and sent as it stands, which is kept as it stands sent or not, and changes no session already made. What it grants and what it requires before registering,
 * where sent, replace the program's whole (CERT-1, CERT-5), and so do the documents it carries (CNT-7).
 */
final readonly class ChangeProgram
{
    /**
     * @param  ProgramCertifications  $programs  Makes or changes the program with its certifications.
     * @param  ProgramResources  $resources  The answer.
     * @param  SessionAccessPlaces  $places  The places a session's registrations open, each found and reached.
     * @param  Programs  $stored  The usual arrangement the program holds now, whose places the caller may not see a save keeps as they stand.
     */
    public function __construct(
        private ProgramCertifications $programs,
        private ProgramResources $resources,
        private SessionAccessPlaces $places,
        private Programs $stored,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeProgramRequest  $request  What changes.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     * @return Program|Refusal A refusal: `currencyRefused` naming the price in another currency than the
     *                         organization's; `ageBandUnknown` naming `ageLines` for a line of an age that
     *                         starts no band; `unknownReference` naming the field of a category, an area
     *                         or a tool not on record, retired, or an area or a tool the caller may not see;
     *                         `sessionIncomplete` naming a price cleared that a published class of it needs;
     *                         `programHasRegistrations` naming `registration` set to none while a coming session holds registrations;
     *                         `unknownReference` naming the field of a certification not on record, deleted or
     *                         not the caller's to reach; `permissionMissing` naming `grantedCertificationIds` or `refreshedCertificationIds`
     *                         for a caller who may not manage certifications; `invalidArgument` naming the field
     *                         where it would require one it grants; `unknownReference` naming `documentIds` for a
     *                         document not on record or retired. Nothing is changed where it refuses.
     */
    public function __invoke(ChangeProgramRequest $request, ProgramRecord|ProgramForAudience $programId): Program|Refusal
    {
        $record = ProgramForAudience::programOf($programId);
        $wrong = ProgramFields::typeRefusal($request, $record->type);
        if ($wrong !== null) {
            return $wrong;
        }
        $sent = $request->access();
        $access = null;
        if ($sent !== null) {
            $onRecord = $this->stored->accessOf([$record])[$record->id];
            $resolved = $this->places->resolve(Caller::of($request), $sent, SessionAccessFields::FIELD.'.', $onRecord);
            if ($resolved instanceof Refusal) {
                return $resolved;
            }
            $access = $this->places->keep(Caller::of($request), $resolved, $onRecord, SessionAccessFields::FIELD.'.');
            if ($access instanceof Refusal) {
                return $access;
            }
        }
        $program = $this->programs->change(Caller::of($request), $record, $request->change(), $access, $request->grantedCertificationIds(), $request->requiredCertificationIds(), $request->editableFields(), $request->documentIds(), $request->itemIds(), $request->refreshedCertificationIds());

        return $program instanceof Refusal ? $program : $this->resources->program($program, Caller::of($request));
    }
}
