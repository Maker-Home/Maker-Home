<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\CreateProgramRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Requests\Sessions\SessionAccessFields;
use App\Http\Resources\Programs\Program;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramResources;
use App\Services\Sessions\SessionAccessPlaces;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a program (docs/design.md EVT-1, EVT-5, AGE-4): what every session of it will share, its name, its
 * description, its prices, materials fee, length and seats and its lines for the age bands. A value left
 * out is none, and zero is free. A band given no line takes part alone. What a session's registrations open is a usual
 * arrangement too (EVT-34): each area and tool one the caller may see, and left out, no place, a quarter of
 * an hour either side of each session, and an outside door that waits for an instructor. What it grants
 * and what it requires before registering are set with it (CERT-1, CERT-5), and so are whether its sessions ask
 * for reviews (EVT-47) and the documents it carries (CNT-7).
 */
final readonly class CreateProgram
{
    /**
     * @param  ProgramCertifications  $programs  Makes or changes the program with its certifications.
     * @param  ProgramResources  $resources  The answer.
     * @param  SessionAccessPlaces  $places  The places a session's registrations open, each found and reached.
     */
    public function __construct(
        private ProgramCertifications $programs,
        private ProgramResources $resources,
        private SessionAccessPlaces $places,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateProgramRequest  $request  The program's facts.
     * @return Program|Refusal A refusal: `currencyRefused` naming the price in another currency than the
     *                         organization's; `ageBandUnknown` naming `ageLines` for a line of an age that
     *                         starts no band; `unknownReference` naming the field of a category, an area
     *                         or a tool not on record, retired, or an area or a tool the caller may not see,
     *                         or of a certification not on record, deleted or not the caller's to reach;
     *                         `permissionMissing` naming `grantedCertificationIds` or `refreshedCertificationIds` for a caller who may not
     *                         manage certifications; `invalidArgument` naming the field where it would require
     *                         one it grants; what the documents' check refuses, as a change refuses it.
     *                         `notAClass` naming each fact of a class sent for an event; `invalidArgument`
     *                         naming `agreementsAsked` for a class sent false. Nothing is made where it refuses.
     */
    public function __invoke(CreateProgramRequest $request): Program|Refusal
    {
        $wrong = ProgramFields::typeRefusal($request, $request->type());
        if ($wrong !== null) {
            return $wrong;
        }
        $sent = $request->access();
        $access = $sent === null ? null : $this->places->resolve(Caller::of($request), $sent, SessionAccessFields::FIELD.'.', null);
        if ($access instanceof Refusal) {
            return $access;
        }
        $program = $this->programs->create(Caller::of($request), $request->program(), $access, $request->grantedCertificationIds(), $request->requiredCertificationIds(), $request->editableFields(), $request->itemIds(), $request->refreshedCertificationIds(), $request->documentIds());

        return $program instanceof Refusal ? $program : $this->resources->program($program, Caller::of($request));
    }
}
