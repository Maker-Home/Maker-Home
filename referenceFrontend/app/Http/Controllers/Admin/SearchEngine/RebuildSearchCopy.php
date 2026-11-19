<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\SearchEngine;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SearchGroup;
use App\ApiClient\StartSearchRebuildRequest;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Search\SearchGroupWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/searchEngine/rebuilds`: rebuild the search copy from the records (startSearchRebuild,
 * docs/design.md R602), of the type the form names in `group`, or of every type where it names none; a
 * type it does not know is refused here and rebuilds nothing. The
 * API answers at once and the rebuild runs afterwards; a refusal, search not set up or a run already at
 * work, is shown in the API's words.
 */
final readonly class RebuildSearchCopy implements ProvenAction
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The search page.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * Rebuild.
     *
     * @param  Request  $request  The form, which is offered again after a reauthentication.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('admin.searchEngine');
        $group = $request->input(ShowSearchEngine::GROUP);

        $group = is_string($group) ? $group : null;

        return $this->answers->carryOut($this, $request, 'startSearchRebuild', [], ['group' => $group], $group === null ? [] : [ShowSearchEngine::GROUP => $group], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `group`: a type's key, or null for every type.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $named = $data['group'] ?? null;
        $group = is_string($named) && $named !== '' ? SearchGroup::tryFrom($named) : null;
        if ($group === null && is_string($named) && $named !== '') {
            return new ShownRefusal(RefusalCode::Malformed->value, 'There is no such type to rebuild. Choose one from the list.');
        }
        $started = $this->api->startSearchRebuild(new StartSearchRebuildRequest($group ?? Omitted::Field));
        if ($started instanceof Refusal) {
            return $this->refusals->forPerson($started, 'startSearchRebuild');
        }

        return $group === null
            ? 'The search index is being rebuilt. It may take a few minutes.'
            : 'The search index of '.mb_strtolower(SearchGroupWords::heading($group)).' is being rebuilt. It may take a few minutes.';
    }
}
