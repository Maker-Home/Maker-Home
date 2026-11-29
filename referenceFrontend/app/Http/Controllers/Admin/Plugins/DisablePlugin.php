<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\PluginState;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Turns a plugin off (docs/design.md INT-15, INT-12), by `disablePlugin`, which asks for a reauthentication each time.
 * The API refuses switching one off while something still depends on it, in its own words. A plugin whose
 * files are missing is disabled from the list of plugins, which is where the person is brought back to.
 * Pressed on a plugin's page, in its More, it leads back to that page, keeping where the page was opened
 * from, as the query carries it or, after the dialog that confirms it is you, as the form carries it.
 */
final readonly class DisablePlugin
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the record's tag.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse
    {
        // A plugin whose files are missing has no page of its own: it is disabled from the list, and the list is drawn again.
        $page = FormInput::sent($request, 'from') === 'list' ? $this->urls->route('admin.plugins') : $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('disablePlugin', $page, [RecordTags::FIELD => '']);
        }

        return $this->answers->settle(
            $this->api->disablePlugin($pluginId, $etag),
            'disablePlugin',
            $page,
            IntegrationWords::pluginStateDone(PluginState::Off),
            new ReauthenticationFor(['pluginId' => $pluginId], $request),
            [RecordTags::FIELD => $etag],
        );
    }
}
