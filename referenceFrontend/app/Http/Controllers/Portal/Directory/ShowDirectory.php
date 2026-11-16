<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Directory;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/directory?search=…`: the member directory (docs/design.md POR-14, DIR-1 to DIR-3). A search
 * box, and the people it finds by their name and what each chose to show, in name order, each linked to
 * their entry, a page at a time (`searchDirectory`); with no words typed, everyone listed. Beside it the
 * person's own listing: whether they are in it, why not where their age keeps them out, and Change, which
 * opens its form in a modal (`readDirectoryListing`). Two calls. Only a member in good standing or grace
 * may search, so the menu offers the page to them alone; anyone else who opens it is shown the API's
 * refusal where the people would be, and their own listing.
 *
 * The member's search box leads here with the words typed, under the same field ({@see TypedWords}).
 */
final readonly class ShowDirectory
{
    /** The page's title. */
    public const string TITLE = 'Directory';

    /** The query's field that carries the cursor of the next page. */
    public const string CURSOR_FIELD = 'cursor';

    /** How many people one page shows. */
    public const int PAGE_SIZE = 25;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is searching.
     * @param  PortalAnswers  $answers  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose query may carry the words and the cursor.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $words = TypedWords::from($request);
        $cursor = FormInput::query($request, self::CURSOR_FIELD);
        $found = $this->api->searchDirectory($words->none() ? null : $words->text, $cursor !== null && $cursor !== '' ? $cursor : null, self::PAGE_SIZE);
        $listing = $this->api->readDirectoryListing($token->personId);

        return new Response($this->views->make('portal.directory.show', [
            'words' => $words->text,
            'people' => $found instanceof Refusal ? [] : $found->items,
            'nextCursor' => $found instanceof Refusal ? null : $found->nextCursor,
            'searchRefused' => $found instanceof Refusal ? $this->refusals->forPerson($found, 'searchDirectory') : null,
            'listing' => $listing instanceof Refusal ? null : $listing,
            'listingRefused' => $listing instanceof Refusal ? $this->refusals->forPerson($listing, 'readDirectoryListing') : null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
