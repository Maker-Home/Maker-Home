<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiPool;
use App\ApiClient\Plan;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What a plan's page, and a new plan's, opens to the person (docs/design.md MEM-3, ACC-16): the view draws a
 * group disabled with the kit's sentence where it is closed ({@see ShowPlan}, {@see ShowCreatePlan}), and a group
 * drawn disabled sends nothing, not even the values it was drawn with, so the save has nothing of it to read
 * ({@see ChangePlan}, {@see CreatePlan}). The save asks the same operations, and leaves a group out by itself
 * only where the token was read and says the person may not make the call: where the token cannot be read,
 * what was typed is sent and the server decides. A plan's Save sets what its people are charged and where and
 * when they may go in, so which operation opens which group is written here once.
 */
final readonly class PlanScreen
{
    /** The most programs the choice of the program a first term starts after reads. */
    private const int PROGRAMS_READ = 200;

    /** What the group Areas says where the list of areas it offers could not be read. */
    public const string AREAS_UNREAD = 'The areas can\'t be changed until they can be read again.';

    /**
     * @param  CurrentPerson  $person  What the person may do.
     * @param  PlanAreaChoices  $areaChoices  The areas the group Areas offers.
     * @param  RefusalsForPeople  $refusals  A refused list of areas or of programs, as the page shows it.
     * @param  ApiPool  $pool  The list of programs the plan's first term may start after.
     */
    public function __construct(
        private CurrentPerson $person,
        private PlanAreaChoices $areaChoices,
        private RefusalsForPeople $refusals,
        private ApiPool $pool,
    ) {}

    /**
     * What the plan's form draws (ShowPlan, ShowCreatePlan): which groups are open ({@see fieldsOpen()}), the
     * areas the group Areas offers, whether each may be opened at its page, and the refusal of the list of
     * areas where it was refused or could not be read. A list that could not be read costs the group Areas
     * alone: it is drawn closed with the areas the plan grants and the refusal, so it sends nothing, and the
     * rest of the page draws.
     *
     * @param  ?Plan  $plan  The plan as read; null for a new plan.
     * @return array{open: array{plan: bool, areas: bool, programs: bool}, areaChoices: list<array{id: string, name: string, depth: int, retired: bool}>, areasRefused: ?ShownRefusal, programs: ?list<Program>, programsRefused: ?ShownRefusal}
     */
    public function drawn(?Plan $plan): array
    {
        $open = $this->fieldsOpen($plan === null);
        $askedPrograms = $open['programs'] ? $this->pool->listPrograms(limit: self::PROGRAMS_READ) : null;
        $choices = $open['areas'] ? $this->areaChoices->around($plan) : PlanAreaChoices::grantedOnly($plan);
        $refused = null;
        if ($choices instanceof Refusal) {
            $refused = $this->refusals->forPerson($choices, 'listAreas');
            $choices = PlanAreaChoices::grantedOnly($plan);
            $open['areas'] = false;
        }

        $programs = null;
        $programsRefused = null;
        if ($askedPrograms !== null) {
            $listed = $askedPrograms->answer();
            if ($listed instanceof Refusal) {
                $programsRefused = $this->refusals->forPerson($listed, 'listPrograms');
                $open['programs'] = false;
            } else {
                $programs = array_values(array_filter($listed->items, static fn (Program $program): bool => $program->retiredAt === null));
            }
        }

        return ['open' => $open, 'areaChoices' => $choices, 'areasRefused' => $refused, 'programs' => $programs, 'programsRefused' => $programsRefused];
    }

    /**
     * Which groups of the plan's form are open to the person: `plan`, its own fields and its hours, to a person
     * who may change a plan (createPlan for a new one); `areas`, the areas it grants, to such a person who may
     * also list the areas, which the group offers; `programs`, the program its first term starts after, to such a
     * person who may also list the programs, which the choice offers (MEM-24).
     *
     * @param  bool  $new  Whether the form makes a new plan.
     * @return array{plan: bool, areas: bool, programs: bool}
     */
    public function fieldsOpen(bool $new): array
    {
        $plan = $this->person->mayCall($new ? 'createPlan' : 'changePlan');

        return ['plan' => $plan, 'areas' => $plan && $this->person->mayCall('listAreas'), 'programs' => $plan && $this->person->mayCall('listPrograms')];
    }
}
