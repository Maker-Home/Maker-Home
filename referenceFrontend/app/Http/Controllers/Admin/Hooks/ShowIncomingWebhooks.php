<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\IncomingWebhookList;
use App\ApiClient\IncomingWebhookState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Provider;
use App\ApiClient\ProviderList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProofFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The log of incoming webhooks (docs/design.md OPS-13, INT-9, ADM-5), by `listIncomingWebhooks`: every
 * call a provider's outside system made and where its processing stands, filtered by provider and state
 * as the operation takes them, a page at a time. The operation asks for a recent fresh proof.
 *
 * The providers are offered by name, by `listProviders`, where the person may list them: those that
 * receive calls, and a provider is named so in the list too; otherwise the provider is typed by its id,
 * which its own page shows. A filter the API refuses keeps the form on the page with the field marked,
 * in the API's words.
 */
final readonly class ShowIncomingWebhooks
{
    /** The most providers offered: more than any installation has. */
    private const int MOST_PROVIDERS = 200;

    /** The fields of the filter form, as the operation names them. */
    private const array FILTERS = ['providerId', 'state'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page, or the fresh proof.
     * @param  RefusalsForPeople  $refusals  A refused filter as the form shows it.
     * @param  CurrentPerson  $permissions  Whether the providers can be listed.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private RefusalsForPeople $refusals,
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
        $state = IncomingWebhookState::tryFrom(FormInput::query($request, 'state') ?? '');
        $filters = array_filter(['providerId' => $providerId, 'state' => $state?->value]);
        $answer = $this->api->listIncomingWebhooks($providerId, $state, FormInput::query($request, 'cursor'));
        $filterRefusal = $answer instanceof Refusal && self::refusesAFilter($answer) ? $this->refusals->forPerson($answer, 'listIncomingWebhooks') : null;
        if (! $answer instanceof IncomingWebhookList && $filterRefusal === null) {
            return $this->answers->unreadable($answer, 'listIncomingWebhooks', 'Incoming webhooks', new ProofFor([], $request));
        }
        $providers = $this->permissions->holds(PermissionKey::SystemProviderView) ? $this->api->listProviders(null, null, null, self::MOST_PROVIDERS) : null;
        $names = [];
        foreach ($providers instanceof ProviderList ? $providers->items : [] as $provider) {
            $names[$provider->id] = $provider->name;
        }

        $page = $this->views->make('admin.hooks.incoming', [
            'calls' => $answer instanceof IncomingWebhookList ? $answer->items : [],
            'providerId' => $providerId,
            'state' => $state,
            'providers' => $providers instanceof ProviderList ? array_values(array_filter($providers->items, static fn (Provider $provider): bool => $provider->incomingWebhookAddress !== null)) : null,
            'names' => $names,
            'filterRefusal' => $filterRefusal,
            'firstPage' => $this->urls->route('admin.incomingWebhooks', $filters),
            'nextPage' => $answer instanceof IncomingWebhookList && $answer->nextCursor !== null ? $this->urls->route('admin.incomingWebhooks', [...$filters, 'cursor' => $answer->nextCursor]) : null,
        ]);

        return $filterRefusal === null ? $page : new Response($page->render(), AdminAnswers::statusOf($filterRefusal));
    }

    /**
     * Whether the API refused the list for a filter the form sent, which the form can mark.
     *
     * @param  Refusal  $refusal  The API's refusal.
     */
    private static function refusesAFilter(Refusal $refusal): bool
    {
        return $refusal->error->code === RefusalCode::Malformed->value
            && array_intersect(array_map('strval', array_keys($refusal->error->fields)), self::FILTERS) !== [];
    }
}
