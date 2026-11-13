<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Providers;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProviderStateRequest;
use App\ApiClient\ProviderState;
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
 * Sends a provider's new state (docs/design.md INT-15, INT-12), by `changeProviderState`, which asks for
 * a fresh proof each time. The API refuses a provider built for another version of its interface, and
 * switching one off while something still depends on it, each in its own words.
 */
final readonly class ChangeProviderState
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
     * @param  string  $providerId  The installed provider's id.
     */
    public function __invoke(Request $request, string $providerId): RedirectResponse
    {
        $page = $this->urls->route('admin.providers.show', ['providerId' => $providerId]);
        $state = ProviderState::tryFrom(FormInput::sent($request, 'state') ?? '');
        if ($state === null) {
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose the state to put the provider in.', ['state' => 'Choose one of the states.']), $page);
        }

        return $this->answers->settle(
            $this->api->changeProviderState($providerId, new ChangeProviderStateRequest($state)),
            'changeProviderState',
            $page,
            'The provider is now '.mb_strtolower(IntegrationWords::providerState($state)).'.',
            new ProofFor(['providerId' => $providerId], $request),
        );
    }
}
