<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRunList;
use App\ApiClient\ImportRunState;
use App\ApiClient\ListedCapability;
use App\ApiClient\PermissionKey;
use App\ApiClient\ProviderList;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The import runs (docs/design.md MIG-3, MIG-6), by `listImportRuns`, filtered by import source and state
 * as the operation takes them, a page at a time; with the form that starts a run, a dry run unless the
 * person chooses otherwise, for a person the API says may run imports, and the form that brings one
 * person up to date from the source (MIG-29) for a person who may refresh one.
 *
 * The import sources offered are the providers of that capability, by `listProviders`, where the person
 * may list them; otherwise the source is typed by its id.
 */
final readonly class ShowImportRuns
{
    /** The most import sources offered: more than any installation has. */
    private const int MOST_SOURCES = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  CurrentPerson  $permissions  Which forms to offer.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private CurrentPerson $permissions,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `providerId`, `state` and `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $providerId = FormInput::query($request, 'providerId');
        $state = ImportRunState::tryFrom(FormInput::query($request, 'state') ?? '');
        $answer = $this->api->listImportRuns($providerId, $state, FormInput::query($request, 'cursor'));
        if (! $answer instanceof ImportRunList) {
            return $this->answers->unreadable($answer, 'listImportRuns', 'Imports');
        }
        $filters = array_filter(['providerId' => $providerId, 'state' => $state?->value]);
        $sources = $this->permissions->holds(PermissionKey::SystemProviderView)
            ? $this->api->listProviders(ListedCapability::ImportSource, null, null, self::MOST_SOURCES)
            : null;

        return $this->views->make('admin.imports.index', [
            'runs' => $answer->items,
            'providerId' => $providerId,
            'state' => $state,
            'sources' => $sources instanceof ProviderList ? $sources->items : null,
            'firstPage' => $this->urls->route('admin.imports', $filters),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.imports', [...$filters, 'cursor' => $answer->nextCursor]),
            'mayRun' => $this->permissions->holds(PermissionKey::SystemImportRun),
            'mayRefresh' => $this->permissions->holds(PermissionKey::MembersPersonRefresh),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
