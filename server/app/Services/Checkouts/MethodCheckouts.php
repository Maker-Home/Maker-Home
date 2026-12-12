<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Payments\PaymentPluginUse;
use App\Http\Requests\Checkouts\SaveMethodCheckoutRequest;
use App\Models\People\Person;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Checkouts\CheckoutBeginning;
use App\Support\Checkouts\StartedCheckout;
use App\Support\Refusal;

/**
 * The start of a checkout that saves a payment method and charges nothing (docs/design.md PAY-9, PAY-46,
 * PAY-47), for savePaymentMethod and replacePaymentMethod alike: the plugin must be offered for it by the
 * payment settings (PAY-4), the recurring column for a person's own and the column of what an admin may
 * charge to for someone else's, and save a method, and a saving beside a method already saved is refused, to be a replacement with its reauthentication. A
 * person on their own record is never challenged or paused by the checkout guard, which is asked as for
 * any start.
 */
final readonly class MethodCheckouts
{
    /**
     * @param  Checkouts  $checkouts  Begins it.
     * @param  CheckoutCallers  $callers  The caller and the guard's attempt.
     * @param  PaymentPluginOffers  $offers  The plugins offered for it.
     * @param  PaymentMethods  $methods  Whether the person has a saved method.
     * @param  RecordAuthorization  $authorization  How the caller reaches the person.
     */
    public function __construct(
        private Checkouts $checkouts,
        private CheckoutCallers $callers,
        private PaymentPluginOffers $offers,
        private PaymentMethods $methods,
        private RecordAuthorization $authorization,
    ) {}

    /**
     * Start it.
     *
     * @param  SaveMethodCheckoutRequest  $request  The plugin, and a redirect's addresses.
     * @param  Person  $person  Whose method it is.
     * @param  CheckoutMethodSaving  $saving  Saved where none is, or in place of the saved one.
     * @return StartedCheckout|Refusal A refusal with code `methodAlreadySaved` for a saving beside a saved
     *                                 method; `pluginNotOffered` for a plugin not offered for it or that saves no
     *                                 method; and each refusal of beginning a checkout.
     *
     * @throws \LogicException For a saving that saves nothing.
     */
    public function start(SaveMethodCheckoutRequest $request, Person $person, CheckoutMethodSaving $saving): StartedCheckout|Refusal
    {
        if (! $saving->saves()) {
            throw new \LogicException('A checkout that charges nothing saves a method.');
        }
        $reached = $this->authorization->listGrantingRelationships(Caller::of($request), [Permission::MoneyPaymentMethodMineSave, Permission::MoneyPaymentMethodMineReplace], $person);
        // A caller who reaches the person through no relationship saves it for someone else (PAY-4).
        $use = PaymentPluginUse::forCheckout($reached === [], true, []);
        $plugin = $this->offers->offeredFor($request->pluginId(), $use);
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        if (! PaymentPluginOffers::savesMethod($plugin)) {
            return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay does not save a payment method. Choose another.', 'The plugin charges no saved method, so it saves none: read listPaymentPlugins and choose one with savesMethod.', ['pluginId' => 'This is not a plugin that saves a method.']);
        }
        if ($saving === CheckoutMethodSaving::Save && $this->methods->savedFor($person) !== null) {
            return new Refusal(RefusalCode::MethodAlreadySaved, 'A payment method is saved already. Replace it instead.', 'The person has a saved method: replace it with replacePaymentMethod, which asks a reauthentication (PAY-46).');
        }
        $own = in_array(Relationship::Own, $reached, true);
        $startedBy = $this->callers->personOf($request);

        return $this->checkouts->begin(new CheckoutBeginning(
            $person,
            [],
            $plugin,
            $use,
            CheckoutPurpose::SavedMethod,
            $saving,
            Checkouts::SAVING_DESCRIPTION,
            $request->returnAddress(),
            $request->cancelAddress(),
            $request->returnState(),
            $this->callers->attemptOf($request, $own ? $person : null),
            $request->challengeAnswer(),
            $startedBy === null ? null : ActedBy::person($startedBy),
        ));
    }
}
