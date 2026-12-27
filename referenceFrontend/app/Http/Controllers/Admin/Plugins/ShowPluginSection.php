<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiPool;
use App\ApiClient\PluginSection;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plugins/{pluginId}/sections/{sectionKey}`: a section of a plugin's page that one of its actions
 * opens, as a page of its own, which the dialog shows (INT-6, API-5).
 *
 * A form is its fields and one Save whose words are its action's, drawn disabled where the person may not
 * use the action, with the kit's sentence or the plugin's reason; a refusal is drawn on it in the server's
 * words, so a refusal in the dialog is drawn in the dialog. A form of more than five fields, or one that holds
 * a secret, is this page alone and is sent as a page. A table is its rows a page at a time, by the cursor in
 * the query, and Close. It reads the section alone.
 */
final readonly class ShowPluginSection
{
    /**
     * @param  CurrentPerson  $permissions  Which controls to offer, asked with the section.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  IdempotencyKeys  $keys  The key the form's action sends.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $permissions,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with a table's `cursor` and where the plugin's page was opened from, in its query.
     * @param  string  $pluginId  The installed plugin's id.
     * @param  string  $sectionKey  The section's key.
     */
    public function __invoke(Request $request, string $pluginId, string $sectionKey): View|Response|RedirectResponse
    {
        $this->permissions->token();
        $section = $this->pool->readPluginSection($pluginId, $sectionKey, FormInput::query($request, 'cursor'))->answer();
        if (! $section instanceof PluginSection) {
            return $this->responses->unreadable($section, 'readPluginSection', 'Plugin');
        }
        $kept = OpenedFrom::kept($request);
        $action = $section->form?->action;

        return $this->views->make('admin.plugins.section', [
            'pluginId' => $pluginId,
            'section' => $section,
            'kept' => $kept,
            'back' => $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...$kept]),
            'formFaults' => FormFaults::fromSession($request->session()),
            'actionKey' => $action === null ? null : $this->keys->forForm($request, InvokePluginAction::form($action->key)),
            'cursorAt' => fn (?string $cursor): ?string => $cursor === null ? null : $this->urls->route('admin.plugins.section', ['pluginId' => $pluginId, 'sectionKey' => $sectionKey, ...$kept, 'cursor' => $cursor]),
        ]);
    }
}
