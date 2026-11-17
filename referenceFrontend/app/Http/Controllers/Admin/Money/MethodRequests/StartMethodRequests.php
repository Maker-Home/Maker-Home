<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\MethodRequests;

use App\ApiClient\ApiClient;
use App\ApiClient\RecoveryMethodRequestReason;
use App\ApiClient\Refusal;
use App\ApiClient\StartMethodRequestsRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/methodRequests`: ask the people ticked to save a payment method, for the reason chosen
 * (docs/design.md PAY-49, MIG-5, PAY-59, startMethodRequests). The form carries its idempotency key, so
 * a second press asks nobody twice. With no reason or nobody ticked nothing is sent, and the form says
 * so. On to the list of requests; a refusal goes back to the form in the API's words.
 */
final readonly class StartMethodRequests
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the list.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `reason`, `personIds[]` and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.methodRequests.create');
        $reason = RecoveryMethodRequestReason::tryFrom(FormInput::text($request, 'reason'));
        $personIds = array_values(array_unique(FormInput::values($request, 'personIds')));
        $faults = array_filter([
            'reason' => $reason === null ? 'Choose why they are asked.' : null,
            'personIds' => $personIds === [] ? 'Tick at least one person to ask.' : null,
        ]);
        if ($reason === null || $personIds === []) {
            return $this->forms->notSent($request, ShowStartMethodRequests::FORM, $backTo, $faults);
        }
        $started = $this->api->startMethodRequests(new StartMethodRequestsRequest($reason, $personIds), MoneyForms::key($request));
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'startMethodRequests', ShowStartMethodRequests::FORM, $backTo);
        }
        $count = count($started->requests);

        return $this->outcome->done($request, $this->urls->route('admin.methodRequests.index'),
            ($count === 1 ? '1 person is' : $count.' people are').' asked to save a payment method. The messages go out shortly.');
    }
}
