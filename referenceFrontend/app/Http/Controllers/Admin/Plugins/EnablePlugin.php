<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\PluginState;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Turns a plugin on (docs/design.md INT-15, INT-12), by `enablePlugin`, which asks for a reauthentication each time.
 * The API refuses a plugin built for another version of its interface, in its own words. It leads back to
 * the plugin's page, keeping where the page was opened from, as the query carries it or, after the dialog
 * that confirms it is you, as the form carries it.
 */
final readonly class EnablePlugin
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
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('enablePlugin', $page, [RecordTags::FIELD => '']);
        }

        return $this->answers->settle(
            $this->api->enablePlugin($pluginId, $etag),
            'enablePlugin',
            $page,
            IntegrationWords::pluginStateDone(PluginState::InUse),
            new ReauthenticationFor(['pluginId' => $pluginId], $request),
            [RecordTags::FIELD => $etag],
        );
    }
}
