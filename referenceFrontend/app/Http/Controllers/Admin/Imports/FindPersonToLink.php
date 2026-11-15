<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plugin;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/imports/{importRunId}/links`: find the person here that a record a run could not place is
 * (docs/design.md MIG-25), by the words of their name or email address (`listPeople`), a page at a time.
 * The record is the one the run's page names by its reference in the query, beside the run's source, read
 * with `readImportRun` and named by `readPlugin` where the person may read plugins. Each person found
 * leads to the confirm that names them before anything is sent ({@see ConfirmImportLink}). A search the
 * API refuses is shown under the box, which stays, under the status that fits the refusal.
 */
final readonly class FindPersonToLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  A refused read of the run as a page.
     * @param  AdminAnswers  $pages  The one refused page.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  CurrentPerson  $permissions  Whether to name the source.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private CurrentPerson $permissions,
        private Factory $views,
    ) {}

    /**
     * The search, and what it found.
     *
     * @param  Request  $request  The request, with `sourceReference`, `search` and `cursor` in its query.
     * @param  string  $importRunId  The run whose record is linked.
     */
    public function __invoke(Request $request, string $importRunId): Response|RedirectResponse
    {
        $sourceReference = FormInput::query($request, 'sourceReference');
        if ($sourceReference === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('malformed', 'That link is incomplete. Go to the import run and choose the record from its list.'), 'Link a record');
        }
        $run = $this->api->readImportRun($importRunId);
        if (! $run instanceof ImportRun) {
            return $this->answers->unreadable($run, 'readImportRun', 'Link a record');
        }
        $search = FormInput::query($request, 'search');
        $people = $search === null ? null : $this->api->listPeople(search: $search, cursor: FormInput::query($request, 'cursor'));
        $refusal = $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : null;

        return new Response($this->views->make('admin.imports.findPerson', [
            'run' => $run,
            'sourceName' => self::sourceName($this->api, $this->permissions, $run),
            'sourceReference' => $sourceReference,
            'search' => $search,
            'people' => $people instanceof Refusal ? null : $people,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }

    /**
     * The run's source by its name, where the person may read plugins; null otherwise, and the page then
     * names it by its id.
     *
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $permissions  Whether the person may read plugins.
     * @param  ImportRun  $run  The run.
     */
    public static function sourceName(ApiClient $api, CurrentPerson $permissions, ImportRun $run): ?string
    {
        $source = $permissions->holds(PermissionKey::SystemPluginView) ? $api->readPlugin($run->pluginId) : null;

        return $source instanceof Plugin ? $source->name : null;
    }
}
