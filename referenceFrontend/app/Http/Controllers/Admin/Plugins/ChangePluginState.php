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
use App\Support\Admin\ProofFor;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends a plugin's new state (docs/design.md INT-15, INT-12), by `changePluginState`, which asks for
 * a fresh proof each time. The API refuses a plugin built for another version of its interface, and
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
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose the state to put the plugin in.', ['state' => 'Choose one of the states.']), $page);
        }

        return $this->answers->settle(
            $this->api->changePluginState($pluginId, new ChangePluginStateRequest($state)),
            'changePluginState',
            $page,
            'The plugin is now '.mb_strtolower(IntegrationWords::pluginState($state)).'.',
            new ProofFor(['pluginId' => $pluginId], $request),
        );
    }
}
