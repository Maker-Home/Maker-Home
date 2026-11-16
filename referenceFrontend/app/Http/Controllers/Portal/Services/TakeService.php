<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\TakeServiceRequest;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ServiceWords;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/services/{serviceId}/terms/{serviceTermId}/holdings`: take the service on that term
 * (docs/design.md POR-6, SVC-2, W-20, `takeService`). A free unit is held for the member at once and the
 * days up to their next billing day are charged to their saved card. The charge is carried out by a
 * worker, so the browser goes on to the charge's page, which waits for it and says what came of it; a
 * take priced at nothing orders no charge and goes back to the Services page, which shows it. The form's
 * key is sent once, so a second press takes it once. A refusal, such as no unit free or no saved card,
 * goes back to the page the press was made on, in the API's words.
 */
final readonly class TakeService
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is taking it.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take it.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $serviceId  The service's id, from the path.
     * @param  string  $serviceTermId  The term's id, from the path.
     */
    public function __invoke(Request $request, string $serviceId, string $serviceTermId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.services.take', ['serviceId' => $serviceId, 'serviceTermId' => $serviceTermId], false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowTakeService::FORM, $backTo);
        }
        $taken = $this->api->takeService($token->personId, new TakeServiceRequest($serviceTermId), PaymentForms::keyOf($request, $this->keys));
        if ($taken instanceof Refusal) {
            return $this->outcome->refused($request, $taken, 'takeService', ShowTakeService::FORM, $backTo, ['personId' => $token->personId]);
        }
        if ($taken->charge !== null) {
            return new RedirectResponse($this->urls->route('portal.services.charge', ['chargeId' => $taken->charge->id], false), 303);
        }
        $holding = $taken->holding;

        return $this->outcome->done($request, $this->urls->route('portal.services', [], false), 'You now have '.$holding->serviceName.'.'
            .($holding->unit !== null ? ' Yours is '.ServiceWords::unit($holding->unit).'.' : ''));
    }
}
