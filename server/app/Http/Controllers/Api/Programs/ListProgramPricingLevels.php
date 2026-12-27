<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Programs\ListProgramPricingLevelsRequest;
use App\Http\Resources\Sessions\PricingLevel;
use App\Models\Programs\Program;
use App\Services\Sessions\PricingLevels;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelDetails;

/**
 * List a program's pricing levels (EVT-43), in their order: those in force, which its read gives too, or the
 * retired ones alone, which a person registered at one keeps and nobody new is offered. A client that shows a
 * retired level beside those in force reads it. A caller who reads the program reads those in force; the
 * retired ones are given only to a caller who holds the permission to manage every program, and list nothing
 * for anyone else. Held whole and paged by the shared pager: the levels of a program are read in one statement.
 */
final readonly class ListProgramPricingLevels
{
    /**
     * @param  PricingLevels  $levels  The program's levels.
     * @param  Authorizer  $permissions  Whether the caller manages every program.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PricingLevels $levels,
        private Authorizer $permissions,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the levels.
     *
     * @param  ListProgramPricingLevelsRequest  $request  The filter and the page.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     * @return Page<PricingLevel>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListProgramPricingLevelsRequest $request, Program|ProgramForAudience $programId): Page|Refusal
    {
        $program = ProgramForAudience::programOf($programId);
        $retired = $request->retired();
        $shown = ! $retired || $this->permissions->checkAllRecords(Caller::of($request), Permission::EventsProgramEdit) === true;
        $levels = $shown ? array_values(array_filter($this->levels->ofPrograms([$program->id])[$program->id] ?? [], static fn (PricingLevelDetails $level): bool => $level->retired === $retired)) : [];
        $sliced = $this->pager->slice($levels, $request->page(), static fn (PricingLevelDetails $level): string => $level->publicId()->value, boundTo: 'programPricingLevels:'.$program->public_id.($retired ? ':retired' : ''));
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(static fn (PricingLevelDetails $level): PricingLevel => PricingLevel::of($level), $sliced->items));
    }
}
