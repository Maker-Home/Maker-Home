<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions/secondFactorResets`: find the person whose second factor is to be reset, by the
 * words of their name or email address (`listPeople`, docs/design.md SEC-61), each found with the way to
 * reset theirs behind a dialog that says what happens. A search the API refuses is shown under the box, under the status that fits the refusal.
 */
final readonly class FindPersonForReset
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
     * @param  Request  $request  The request, with the search and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $search = FormInput::query($request, 'search');
        $people = $search === null ? null : $this->api->listPeople(search: $search, cursor: FormInput::query($request, 'cursor'));
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;

        return new Response($this->views->make('admin.sessions.resets', [
            'search' => $search,
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
