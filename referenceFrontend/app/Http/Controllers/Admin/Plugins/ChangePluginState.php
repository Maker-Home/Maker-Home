<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePluginStateRequest;
use App\ApiClient\PluginState;
use App\ApiClient\RefusalCode;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends a plugin's new state (docs/design.md INT-15, INT-12), by `changePluginState`, which asks for
 * a reauthentication each time. The API refuses a plugin built for another version of its interface, and
 * switching one off while something still depends on it, each in its own words.
 */
final readonly class ChangePluginState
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
     * Send the state.
     *
     * @param  Request  $request  The form, with `state`.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse
    {
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]);
        $state = PluginState::tryFrom(FormInput::sent($request, 'state') ?? '');
        if ($state === null) {
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose what to set the plugin to.', ['state' => 'Choose one.']), $page);
        }

        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('changePluginState', $page, [RecordTags::FIELD => '']);
        }

        return $this->answers->settle(
            $this->api->changePluginState($pluginId, new ChangePluginStateRequest($state), $etag),
            'changePluginState',
            $page,
            IntegrationWords::pluginStateDone($state),
            new ReauthenticationFor(['pluginId' => $pluginId], $request),
            [RecordTags::FIELD => $etag],
        );
    }
}
