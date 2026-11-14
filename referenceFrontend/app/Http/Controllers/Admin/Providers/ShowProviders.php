<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Providers;

use App\ApiClient\ApiClient;
use App\ApiClient\ListedCapability;
use App\ApiClient\ProviderList;
use App\ApiClient\ProviderState;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The providers (docs/design.md ADM-4, INT-2, INT-15): every provider whose directory is in place, with
 * its capability, its state and its recent faults, by `listProviders`, filtered by capability and state
 * as the operation takes them, a page at a time by the API's cursor.
 */
final readonly class ShowProviders
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `capability`, `state` and `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $capability = ListedCapability::tryFrom(FormInput::query($request, 'capability') ?? '');
        $state = ProviderState::tryFrom(FormInput::query($request, 'state') ?? '');
        $answer = $this->api->listProviders($capability, $state, FormInput::query($request, 'cursor'));
        if (! $answer instanceof ProviderList) {
            return $this->answers->unreadable($answer, 'listProviders', 'Providers');
        }
        $filters = array_filter(['capability' => $capability?->value, 'state' => $state?->value]);

        return $this->views->make('admin.providers.index', [
            'providers' => $answer->items,
            'capability' => $capability,
            'state' => $state,
            'firstPage' => $this->urls->route('admin.providers', $filters),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.providers', [...$filters, 'cursor' => $answer->nextCursor]),
        ]);
    }
}
