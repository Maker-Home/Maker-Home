<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ListPeopleSort;
use App\ApiClient\PermissionKey;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\ApiClient\Standing;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/people`: the list of people (docs/design.md ADM-1, listPeople), with its search, its
 * filters and its sort, each passed to the API as chosen, paged by the API's cursor. The API filters
 * and sorts only on fields the person may see. The plans to filter by are the API's (listPlans), asked
 * only of a person who may see plans. A refusal, a search too short among them, is shown above the
 * list in the API's words.
 */
final readonly class ListPeople
{
    /** The query's values for a yes-or-no filter, and what each asks the API. */
    public const array CHOICES = ['yes' => true, 'no' => false];

    /** The yes-or-no filters, by the query's name, which is the operation's. */
    public const array YES_OR_NO = ['suspended', 'hasSignIn', 'hasChatAccount'];

    /** The most plans offered to filter by: the largest page the API gives. */
    private const int PLANS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters, the sort and the cursor in its query.
     */
    public function __invoke(Request $request): View
    {
        $filters = self::filters($request);
        $choice = static fn (string $name): ?bool => isset($filters[$name]) ? self::CHOICES[$filters[$name]] : null;
        $people = $this->api->listPeople(
            $filters['search'] ?? null,
            isset($filters['standing']) ? Standing::from($filters['standing']) : null,
            $filters['planId'] ?? null,
            $choice('suspended'),
            $choice('hasSignIn'),
            $choice('hasChatAccount'),
            isset($filters['sort']) ? ListPeopleSort::from($filters['sort']) : null,
            $filters['cursor'] ?? null,
        );
        $plans = $this->access->holds(PermissionKey::MembersPlanView) ? $this->api->listPlans(null, self::PLANS) : null;

        return $this->views->make('admin.people.index', [
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null,
            'plans' => $plans instanceof PlanList ? $plans->items : [],
            'filters' => $filters,
            'mayCreate' => $this->access->holds(PermissionKey::MembersPersonCreate),
        ]);
    }

    /**
     * The search, the filters, the sort and the cursor the query holds, each as the API takes it. A value
     * that is not one the operation allows is left out.
     *
     * @param  Request  $request  The request.
     * @return array<string, string> By the operation's parameter name.
     */
    public static function filters(Request $request): array
    {
        $filters = [];
        foreach (['search', 'planId', 'cursor'] as $name) {
            $value = $request->query($name);
            if (is_string($value) && $value !== '') {
                $filters[$name] = $value;
            }
        }
        $standing = $request->query('standing');
        if (is_string($standing) && Standing::tryFrom($standing) !== null) {
            $filters['standing'] = $standing;
        }
        $sort = $request->query('sort');
        if (is_string($sort) && ListPeopleSort::tryFrom($sort) !== null) {
            $filters['sort'] = $sort;
        }
        foreach (self::YES_OR_NO as $name) {
            $value = $request->query($name);
            if (is_string($value) && array_key_exists($value, self::CHOICES)) {
                $filters[$name] = $value;
            }
        }

        return $filters;
    }
}
