<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\IncomingWebhookList;
use App\ApiClient\IncomingWebhookState;
use App\Services\Admin\IntegrationScreenAnswers;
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
 */
final readonly class ShowIncomingWebhooks
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page, or the fresh proof.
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
     * @param  Request  $request  The request, with `providerId`, `state` and `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $providerId = FormInput::query($request, 'providerId');
        $state = IncomingWebhookState::tryFrom(FormInput::query($request, 'state') ?? '');
        $filters = array_filter(['providerId' => $providerId, 'state' => $state?->value]);
        $answer = $this->api->listIncomingWebhooks($providerId, $state, FormInput::query($request, 'cursor'));
        if (! $answer instanceof IncomingWebhookList) {
            return $this->answers->unreadable($answer, 'listIncomingWebhooks', 'Incoming webhooks', new ProofFor([], $request));
        }

        return $this->views->make('admin.hooks.incoming', [
            'calls' => $answer->items,
            'providerId' => $providerId,
            'state' => $state,
            'firstPage' => $this->urls->route('admin.incomingWebhooks', $filters),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.incomingWebhooks', [...$filters, 'cursor' => $answer->nextCursor]),
        ]);
    }
}
