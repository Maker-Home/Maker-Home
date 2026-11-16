<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\ScopeSubjects;
use App\Enums\Catalogue\Permission;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Http\Requests\Checkouts\SaveMethodCheckoutRequest;
use App\Http\Resources\Checkouts\CheckoutsStarted;
use App\Models\Recovery\MethodRequest;
use App\Services\Checkouts\MethodCheckouts;
use App\Services\Recovery\MethodRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Start the checkout that saves a payment method from the link in a request to save one (docs/design.md
 * PAY-49, D130, D227, SEC-32): the press on the page the link opens, with the token it was exchanged for.
 * It saves a method for the person the request asks, charges nothing, and never replaces a saved one. The
 * answer is how the checkout is shown and its secret, given this once. It acts on the one request the token
 * was issued for, `current`, and reaches nothing else of the person. Its checkout is a public one,
 * counted by the caller's address and the link, never as a signed-in payer. It is refused without an
 * `Idempotency-Key`.
 */
final readonly class StartMethodRequestCheckout
{
    /**
     * @param  ScopeSubjects  $subjects  The request the caller's token was issued for.
     * @param  PermissionAnswer  $permissions  Says whether the caller reaches it.
     * @param  MethodRequests  $requests  The person it asks.
     * @param  MethodCheckouts  $checkouts  Starts the checkout.
     */
    public function __construct(
        private ScopeSubjects $subjects,
        private PermissionAnswer $permissions,
        private MethodRequests $requests,
        private MethodCheckouts $checkouts,
    ) {}

    /**
     * Start it.
     *
     * @param  SaveMethodCheckoutRequest  $request  The plugin, and a redirect's addresses.
     * @return CheckoutsStarted|Refusal A refusal with code `notFound` where the token was issued for no
     *                                  request; `methodAlreadySaved` once the person holds a saved method;
     *                                  `pluginNotOffered` for a plugin not on offer or that saves no
     *                                  method; and each refusal of beginning a checkout.
     */
    public function __invoke(SaveMethodCheckoutRequest $request): CheckoutsStarted|Refusal
    {
        $caller = Caller::of($request);
        $subject = $this->subjects->subjectOf($caller);
        if (! $subject instanceof MethodRequest || $this->permissions->forRecord($caller, Permission::MoneyPaymentMethodChange, $subject) !== true) {
            return StandardRefusals::notFound();
        }
        $started = $this->checkouts->start($request, $this->requests->personOf($subject), CheckoutMethodSaving::Save);

        return $started instanceof Refusal ? $started : CheckoutsStarted::of($started);
    }
}
