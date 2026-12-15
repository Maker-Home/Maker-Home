<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Pricing\SetProgramTaxClassRequest;
use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Permissions\RecordPermissions;
use App\Services\Programs\ProgramListVisibility;
use App\Services\Programs\ProgramRecordResource;
use App\Services\Programs\ProgramResources;
use App\Services\Programs\ProgramTaxClasses;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Pricing\LineTypeInPath;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Set one of the lines of every session of a program, the seat (`classSeat`) or the materials fee
 * (`materialsFee`) of one of its pricing levels (EVT-43), apart in a tax class, or put it back in the class of its type (docs/design.md PAY-66,
 * PAY-67, PAY-72, EVT-1): a session's prices are its program's, and so is the class each of its lines is
 * taxed in, from then on, at every session of the program. Setting it apart in a taxed class takes the advice
 * it was set apart on, which the program's row keeps, so its audit entry carries it. A price already worked
 * out keeps the taxes it was worked out with, and a line already invoiced keeps the class it was priced in.
 *
 * Whether a program's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxClass.edit`, with a standing reauthentication, and never by the operations that
 * make or change a program. It is made from the program as the caller read it, with the tag of that read, and
 * answers the program as reading it now gives it to the caller, with its new tag, so a client saves again
 * without reading (API-26). A keeper of the tax table the program's read does not give it to is refused for the
 * permission to view programs before anything is looked for (SEC-10), since a write takes only what its caller
 * is given.
 */
final readonly class SetProgramTaxClass
{
    /**
     * @param  ProgramTaxClasses  $taxClasses  The classes a program's lines are set apart in.
     * @param  ProgramRecordResource  $programs  Whether reading the program gives it to the caller.
     * @param  ProgramResources  $resources  The program as reading it gives it to the caller.
     * @param  ProgramListVisibility  $visibility  Whether the program's read gives the caller the program.
     */
    public function __construct(
        private ProgramTaxClasses $taxClasses,
        private ProgramRecordResource $programs,
        private ProgramResources $resources,
        private ProgramListVisibility $visibility,
    ) {}

    /**
     * Set it apart.
     *
     * @param  SetProgramTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     * @param  LineTypeInPath  $lineType  The type of line the path names.
     * @return Program|Refusal The program as reading it gives it to the caller now. A refusal:
     *                         `permissionMissing` naming `events.program.view` for a program the caller does not
     *                         read; `notFound` for one gone by the time it is locked; `invalidArgument` naming `lineType` for a type that is
     *                         not the seat or the materials fee; `unknownReference` naming `pricingLevelId`
     *                         for none of its levels, or `invalidArgument` naming it where none is named and it
     *                         offers several; `unknownReference` naming `taxClassKey` for a
     *                         key no class has; `invalidArgument` naming `advisedBy` for a taxed class with nobody's
     *                         advice.
     */
    public function __invoke(SetProgramTaxClassRequest $request, ProgramRecord|ProgramForAudience $programId, LineTypeInPath $lineType): Program|Refusal
    {
        $caller = Caller::of($request);
        if ($this->visibility->readsProgram($caller, $programId) !== true) {
            return RecordPermissions::notPermitted($request, Permission::EventsProgramView);
        }
        if ($this->programs->lockAndGet(ResolvedPath::of($request), $caller) === null) {
            return StandardRefusals::notFound();
        }
        $program = ProgramForAudience::programOf($programId);
        $set = $this->taxClasses->set($program, $request->pricingLevelId(), $lineType->type, $request->taxClassKey(), $request->advisedBy());

        return $set instanceof Refusal ? $set : $this->resources->program($program->refresh(), $caller);
    }
}
