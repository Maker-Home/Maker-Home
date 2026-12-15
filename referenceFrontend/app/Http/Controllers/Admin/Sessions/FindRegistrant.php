<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions/{sessionId}/registrations/people`, and the same by POST, which its box, the kit's combobox, asks as a person types: find the person an admin registers for a session,
 * by the words of their name or email address (`listPeople`, docs/design.md ADM-1), ten at a time.
 * Each person found leads to the form that registers them, which opens in a modal
 * ({@see ShowAddRegistration}). A search the API refuses is shown under the search box, which stays.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindRegistrant
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The search, and what it found.
     *
     * @param  Request  $request  The request, with the search and the cursor in its query, or the search in its body for a POST.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $words = TypedWords::sent($request);
        $people = $words->askable() ? $this->api->listPeople(search: $words->text, cursor: FormInput::query($request, 'cursor'), limit: Combobox::ROWS, returnTotalSize: true) : null;
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;

        return new Response($this->views->make('admin.sessions.findRegistrant', [
            'sessionId' => $sessionId,
            'words' => $words->text,
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
