<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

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
 * `GET /admin/roles/people`, and the same by POST, which its box, the kit's combobox, asks as a person types: find the person to give a role to, by the words of their name or email
 * address (`listPeople`, docs/design.md PRM-7), ten at a time. A search the API refuses is shown under
 * the search box, which stays, under the status that fits the refusal.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindPerson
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
     */
    public function __invoke(Request $request): Response
    {
        $words = TypedWords::sent($request);
        $people = $words->askable() ? $this->api->listPeople(search: $words->text, cursor: FormInput::query($request, 'cursor'), limit: Combobox::ROWS, returnTotalSize: true) : null;
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;

        return new Response($this->views->make('admin.roles.people', [
            'words' => $words->text,
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
