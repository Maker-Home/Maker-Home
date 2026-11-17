<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonSort;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\ApiClient\Standing;
use App\Http\Controllers\Admin\Reports\ListViews;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people`: the list of people (docs/design.md ADM-1, listPeople), with its search, its
 * filters and its sort, each passed to the API as chosen, paged by the API's cursor. The API filters
 * and sorts only on fields the person may see. The plans to filter by are the API's (listPlans), asked
 * only of a person who may see plans. A refusal, a search too short among them, is shown above the
 * list in the API's words, on a page answered with the status that refusal has on every screen
 * ({@see AdminAnswers::statusOf()}). Its header offers Saved views and Export of the report `peopleList`
 * ({@see REPORT}), which takes the standing by the same name and none of the list's other filters. Opened
 * with one of the caller's views of it ({@see ListViews::VIEW}), it reads the view and goes to the list of
 * the view's standing.
 */
final readonly class ListPeople
{
    /** The query's values for a yes-or-no filter, and what each asks the API. */
    public const array CHOICES = ['yes' => true, 'no' => false];

    /** The yes-or-no filters, by the query's name, which is the operation's. */
    public const array YES_OR_NO = ['suspended', 'hasSignIn', 'hasChatAccount'];

    /** The report that takes this list's standing. */
    public const string REPORT = 'peopleList';

    /** The list's filters the report takes, by the same names. */
    private const array REPORT_TAKES = ['standing'];

    /** The most plans offered to filter by: the largest page the API gives. */
    private const int PLANS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  ListViews  $listViews  The saved view the list is opened with.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private ListViews $listViews,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters, the sort and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $view = $this->listViews->opened($request, self::REPORT, 'People');
        if ($view instanceof Response) {
            return $view;
        }
        if ($view instanceof SavedView) {
            $standing = Standing::tryFrom($view->parameters['standing'] ?? '');

            return new RedirectResponse($this->urls->route('admin.people.index', $standing === null ? [] : ['standing' => $standing->value]), 303);
        }
        $filters = self::filters($request);
        $choice = static fn (string $name): ?bool => isset($filters[$name]) ? self::CHOICES[$filters[$name]] : null;
        $people = $this->api->listPeople(
            search: $filters['search'] ?? null,
            standing: isset($filters['standing']) ? Standing::from($filters['standing']) : null,
            planId: $filters['planId'] ?? null,
            suspended: $choice('suspended'),
            hasSignIn: $choice('hasSignIn'),
            hasChatAccount: $choice('hasChatAccount'),
            sort: isset($filters['sort']) ? PersonSort::from($filters['sort']) : null,
            cursor: $filters['cursor'] ?? null,
        );
        $plans = $this->access->holds(PermissionKey::MembersPlanView) ? $this->api->listPlans(limit: self::PLANS) : null;
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;

        return new Response($this->views->make('admin.people.index', [
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
            'plans' => $plans instanceof PlanList ? $plans->items : [],
            'filters' => $filters,
            'reportFilters' => array_intersect_key($filters, array_flip(self::REPORT_TAKES)),
            'mayCreate' => $this->access->holds(PermissionKey::MembersPersonCreate),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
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
        if (is_string($sort) && PersonSort::tryFrom($sort) !== null) {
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
