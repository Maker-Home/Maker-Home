<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The search of the roll that an act on one person starts from, Add guardian or Merge (docs/design.md
 * ADM-2, AGE-8, MEM-14): the person is read for their name, so one the caller may not see is answered as
 * on their page (SEC-10), and the roll is searched by the words of a name or an email address
 * (listPeople), ten at a time by its own cursor, only once something is typed. The person themselves is
 * left out of what is found. A search the API refuses is shown under the box, which stays. Each search is
 * a page of its own: its box is a GET form, which a modal does not send.
 */
final readonly class PersonSearch
{
    /** The query's name of the words searched for. */
    public const string FIND = 'find';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /** How many people a page of the search shows. */
    private const int FEW = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page for a refusal of the person.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The search's page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query.
     * @param  string  $personId  The person the act is on.
     * @param  string  $title  The page's title, the act's name.
     * @param  string  $route  The page's own route, which the box sends to.
     * @param  string  $act  What each person found offers: {@see FindGuardian::ACT} or {@see FindMerge::ACT}.
     */
    public function page(Request $request, string $personId, string $title, string $route, string $act): Response
    {
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', $title);
        }
        $find = FormInput::query($request, self::FIND);
        $found = $find === null ? null : $this->pool->listPeople($find, cursor: FormInput::query($request, self::CURSOR), limit: self::FEW, returnTotalSize: true)->answer();
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.people.find', [
            'person' => $person,
            'title' => $title,
            'route' => $route,
            'act' => $act,
            'find' => $find,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
