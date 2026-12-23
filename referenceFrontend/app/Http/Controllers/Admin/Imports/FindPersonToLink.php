<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\Plugin;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\IntegrationScreenResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plugins/{pluginId}/runs/{importRunId}/links`, and the same by POST as a person types in its combobox:
 * find the person here that a record a run could not place is, by the words of their name or email address,
 * ten at a time (MIG-3, MIG-25).
 *
 * The record is the one the query names by its reference, beside the run's source, named where the person
 * may read plugins. Each person found leads to the confirm that names them before anything is sent. A
 * search the API refuses is shown under the box, which stays, under the status that fits the refusal.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindPersonToLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  A refused read of the run as a page.
     * @param  AdminResponses  $pages  The one refused page.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The search, and what it found.
     *
     * @param  Request  $request  The request, with `sourceReference`, `search` and `cursor` in its query, or `search` in its body for a POST.
     * @param  string  $pluginId  The import source's id.
     * @param  string  $importRunId  The run whose record is linked.
     */
    public function __invoke(Request $request, string $pluginId, string $importRunId): Response|RedirectResponse
    {
        $sourceReference = FormInput::query($request, 'sourceReference');
        if ($sourceReference === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('invalidArgument', 'That link is incomplete. Go to the import run and choose the record from its list.'), 'Link a record');
        }
        $run = $this->api->readImportRun($importRunId);
        if (! $run instanceof ImportRun) {
            return $this->responses->unreadable($run, 'readImportRun', 'Link a record');
        }
        $words = TypedWords::sent($request);
        $people = $words->askable() ? $this->api->listPeople(search: $words->text, cursor: FormInput::query($request, 'cursor'), limit: Combobox::ROWS, returnTotalSize: true) : null;
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;

        return new Response($this->views->make('admin.imports.findPerson', [
            'run' => $run,
            'sourceName' => self::sourceName($this->api, $run),
            'sourceReference' => $sourceReference,
            'words' => $words->text,
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }

    /**
     * The run's source by its name, as the API answers it to anyone who may see its runs; null where it is
     * refused, and the page then names it by its id.
     */
    public static function sourceName(ApiClient $api, ImportRun $run): ?string
    {
        $source = $api->readPlugin($run->pluginId);

        return $source instanceof Plugin ? $source->name : null;
    }
}
