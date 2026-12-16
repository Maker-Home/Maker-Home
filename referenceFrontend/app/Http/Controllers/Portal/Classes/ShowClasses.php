<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Addresses\Addresses;
use App\Support\Portal\ClassCatalog;
use App\Support\Portal\ProgramCard;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/classes`: the catalog of the classes a person can come to (docs/design.md EVT-17, POR-8),
 * for every person signed in.
 *
 * The page is the catalog alone, the whole width: the programs of type Class the server lists to the person,
 * grouped as the visitor's Classes page groups them ({@see ClassCatalog}): by category, A to Z, a program
 * under every category it names, "Other classes" last, with the two views, All classes and Coming up, and
 * the chips of the groups, each kept in the address. It has no search by name, since the header's search box
 * finds a class (ADM-13), and words searched for in the address are ignored. Each program is a card
 * ({@see ProgramCard}), one link to the program's page in the modal. Where none is listed, "No classes to
 * show"; where the address narrows them to none, "No results." with Show all classes. The programs are read
 * whole ({@see ClassesReader}). A refusal of the list is drawn in its place, in the server's words.
 *
 * The head has two buttons: Interested in teaching, a plain link to the Teaching page (POR-12), and Suggest
 * a class, which opens its form in the modal ({@see ShowSuggestProgram}). The page holds nothing else of
 * teaching and lists no requests of the person's own.
 *
 * Every press acts in place (public/assets/parts.js): a view and a chip, and the program's page and Suggest
 * a class, each opened in the modal, redraw the catalog ({@see self::CATALOG}), whose cards say whether the
 * person is interested.
 */
final readonly class ShowClasses
{
    /** The page's title, which is its entry in the member's menu. */
    public const string TITLE = 'Classes';

    /** The part that holds the catalog, which a view, a chip and a press in the modal redraw. */
    public const string CATALOG = 'classPrograms';

    /**
     * @param  ClassesReader  $reader  The programs.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  UrlGenerator  $urls  Each program's page, and the forms.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ClassesReader $reader,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose address chooses the view and the group.
     */
    public function __invoke(Request $request): Response
    {
        $chosen = ClassCatalog::chosen($request, searched: false);
        $asked = $this->reader->askPrograms();

        $zone = $this->organization->zone();
        $programs = $this->reader->programs($asked);
        $cards = is_array($programs) ? array_map(fn (Program $program): ProgramCard => ProgramCard::of($program, $this->addresses->program($program), $zone), $programs) : [];
        $groups = ClassCatalog::groups($cards, static fn (ProgramCard $card): array => $card->categories);
        $page = $this->urls->route('portal.classes');

        return new Response($this->views->make('portal.classes.index', [
            'chosen' => $chosen,
            'groups' => $chosen->shown($groups, static fn (ProgramCard $card): bool => $card->scheduled),
            'chips' => $chosen->chips($page, $groups),
            'views' => $chosen->views($page),
            'page' => $page,
            'programsRefused' => $programs instanceof Refusal ? $this->refusals->forPerson($programs, 'listPrograms') : null,
            'suggest' => $this->urls->route('portal.classes.suggest'),
        ])->render());
    }
}
