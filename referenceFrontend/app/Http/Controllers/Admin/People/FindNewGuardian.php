<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/new/guardian`, and the same by POST: Find a person, for the Guardian group of a new person's page
 * (docs/design.md ADM-2, AGE-8), which its Find a person opens in a modal: a search of the roll
 * (listPeople, the view the other searches of a person draw, admin/people/find.blade.php), each person found a link back to New person with them as the guardian
 * ({@see CreatePerson::GUARDIAN_FIELD}). With script public/assets/newPerson.js takes the press and puts the
 * person in the group, sending nothing; with script off the link opens New person with them in it. Nothing
 * is tied here: the guardian is added once the person is made ({@see CreatePerson}). The box's script asks
 * this page by POST as a person types, and reads its rows.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindNewGuardian
{
    /** The page's title. */
    public const string TITLE = 'Find a person';

    /** What each person found offers: to be picked as the guardian. */
    public const string ACT = 'pick';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  RefusalsForPeople  $refusals  A refused search as a person reads it.
     * @param  UrlGenerator  $urls  New person, which each person found leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query, or the words in its body for a POST.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $words = TypedWords::sent($request);
        $found = $words->askable() ? $this->api->listPeople($words->text, cursor: FormInput::query($request, PersonSearch::CURSOR), limit: Combobox::ROWS, returnTotalSize: true) : null;
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;
        $links = [];
        foreach ($found instanceof Refusal || $found === null ? [] : $found->items as $person) {
            $links[$person->id] = $this->urls->route('admin.people.create', [CreatePerson::GUARDIAN_FIELD => $person->id]);
        }

        return new Response($this->views->make('admin.people.find', [
            'person' => null,
            'title' => self::TITLE,
            'route' => 'admin.people.create.guardian',
            'act' => self::ACT,
            'words' => $words->text,
            'found' => $found instanceof Refusal ? null : $found,
            'others' => $found instanceof Refusal || $found === null ? [] : $found->items,
            'links' => $links,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
