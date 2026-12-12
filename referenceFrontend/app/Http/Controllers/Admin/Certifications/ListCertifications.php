<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\CertificationWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\PlaceShown;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications`: the Certifications page (docs/design.md CERT-1, ADM-1): a page of the API's
 * list (listCertifications), by name, deleted ones among them, which keeps to the certifications the
 * caller's limits reach, which the server orders by area, grouped by area ({@see groups()}) under a heading row
 * naming the area. Each row names the certification, which opens its page, how long a period lasts and its status. Over the list stands
 * the list's bar ({@see ListBars}), drawn from what the list declares ({@see CertificationList}): its
 * address is read by the list's reader, which keeps what the operation allows, and an address it had to
 * mend is answered with a redirect to the address as mended. Its Views holds the saved views of the report
 * `certificationList`, and the open one is kept from the address while the bar names it. New certification is drawn where the person may manage
 * certifications. Two calls: the list, and the areas, read beside it where the person may list them, which
 * set the order of the groups.
 */
final readonly class ListCertifications
{
    /** The page's title. */
    public const string TITLE = 'Certifications';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  CertificationList  $certifications  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Places  $places  The areas, whose tree orders the groups.
     */
    public function __construct(
        private CurrentPerson $access,
        private CertificationList $certifications,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
        private ApiPool $pool,
        private Places $places,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(CertificationList::ROUTE, CertificationList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $askedAreas = $this->access->mayCall('listAreas') ? Places::askAreas($this->pool) : null;
        $certifications = $this->certifications->page($query);
        if ($certifications instanceof Refusal) {
            return $this->pages->refusedPage($certifications, 'listCertifications', self::TITLE);
        }
        $areas = $askedAreas === null ? [] : $this->places->allFrom(HardwareLocationType::Area, $askedAreas->answer());

        return new Response($this->views->make('admin.certifications.index', [
            'certifications' => $certifications,
            'groups' => self::groups($certifications->items, $areas instanceof Refusal ? [] : AreaTree::of($areas)->rows),
            'bar' => $bar,
            'filtered' => $query->withoutPage() !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render());
    }

    /**
     * A page's certifications grouped by area, each group headed by its area's name: the whole organization's
     * first, then each area in the order its tree draws it, then any area the tree does not hold, by name. Within
     * a group the certifications keep the list's order.
     *
     * @param  list<Certification>  $certifications  The page's certifications, in the list's order.
     * @param  list<array{area: PlaceShown, depth: int}>  $tree  The areas as their tree draws them; empty where they were not read.
     * @return list<array{heading: string, certifications: list<Certification>}>
     */
    public static function groups(array $certifications, array $tree): array
    {
        $order = [];
        foreach ($tree as $place => $row) {
            $order[$row['area']->id] = $place;
        }
        $groups = [];
        foreach ($certifications as $certification) {
            $key = $certification->area->id ?? '';
            $groups[$key] ??= ['heading' => CertificationWords::area($certification), 'certifications' => []];
            $groups[$key]['certifications'][] = $certification;
        }
        $ranks = [];
        foreach ($groups as $key => $group) {
            $ranks[$key] = $key === '' ? [0, 0, ''] : (isset($order[$key]) ? [1, $order[$key], ''] : [2, 0, mb_strtolower($group['heading'])]);
        }
        uksort($groups, static fn (string|int $one, string|int $other): int => ($ranks[$one] ?? []) <=> ($ranks[$other] ?? []));

        return array_values($groups);
    }
}
