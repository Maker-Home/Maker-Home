<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Providers;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Provider;
use App\ApiClient\ProviderFaultList;
use App\Contracts\RandomSource;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One provider (docs/design.md ADM-4, INT-2, INT-4, INT-6, INT-11, INT-15), by `readProvider`: its
 * capability and interface version, the abilities it declares, the least authority its key needs, the
 * settings its manifest declares and whether each is set, and its recent faults by `listProviderFaults`,
 * a page at a time. A secret setting is never shown back: the API sends none.
 *
 * The forms for its settings, its state and its self-test are offered to a person the API says holds
 * their permissions. The self-test's form carries a new idempotency key each time the page is drawn, so
 * a test sent twice is run once (API-4).
 */
final readonly class ShowProvider
{
    /** How many random bytes an idempotency key is made of. */
    public const int IDEMPOTENCY_BYTES = 16;

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  RefusalsForPeople  $refusals  A refused list of faults as the page shows it.
     * @param  CurrentPerson  $permissions  Which forms to offer.
     * @param  RandomSource  $random  Makes the self-test's idempotency key.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private CurrentPerson $permissions,
        private RandomSource $random,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the faults' `cursor` in its query.
     * @param  string  $providerId  The installed provider's id.
     */
    public function __invoke(Request $request, string $providerId): View|Response|RedirectResponse
    {
        $provider = $this->api->readProvider($providerId);
        if (! $provider instanceof Provider) {
            return $this->answers->unreadable($provider, 'readProvider', 'Provider');
        }
        $faults = $this->api->listProviderFaults($providerId, FormInput::query($request, 'cursor'));
        $page = $this->urls->route('admin.providers.show', ['providerId' => $providerId]);

        return $this->views->make('admin.providers.show', [
            'provider' => $provider,
            'faults' => $faults instanceof ProviderFaultList ? $faults->items : [],
            'faultsRefusal' => $faults instanceof ProviderFaultList ? null : $this->refusals->forPerson($faults, 'listProviderFaults'),
            'firstFaults' => $page,
            'nextFaults' => $faults instanceof ProviderFaultList && $faults->nextCursor !== null ? $page.'?'.http_build_query(['cursor' => $faults->nextCursor]) : null,
            'mayChangeSettings' => $this->permissions->holds(PermissionKey::SystemProviderChangeKeys),
            'mayManage' => $this->permissions->holds(PermissionKey::SystemProviderManage),
            'testKey' => bin2hex($this->random->bytes(self::IDEMPOTENCY_BYTES)),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
