<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Permissions\RecordReach;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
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
 * PAY-47), for savePaymentMethod and replacePaymentMethod alike: the plugin must be on offer and save a
 * method, and a saving beside a method already saved is refused, to be a replacement with its reauthentication. A
 * person on their own record is never challenged or paused by the checkout guard, which is asked as for
 * any start.
 */
final readonly class MethodCheckouts
{
    /**
     * @param  Checkouts  $checkouts  Begins it.
     * @param  CheckoutCallers  $callers  The caller and the guard's attempt.
     * @param  PaymentPluginOffers  $offers  The plugins on offer.
     * @param  PaymentMethods  $methods  Whether the person has a saved method.
     * @param  RecordReach  $reach  How the caller reaches the person.
     */
    public function __construct(
        private Checkouts $checkouts,
        private CheckoutCallers $callers,
        private PaymentPluginOffers $offers,
        private PaymentMethods $methods,
        private RecordReach $reach,
    ) {}

    /**
     * Start it.
     *
     * @param  SaveMethodCheckoutRequest  $request  The plugin, and a redirect's addresses.
     * @param  Person  $person  Whose method it is.
     * @param  CheckoutMethodSaving  $saving  Saved where none is, or in place of the saved one.
     * @return StartedCheckout|Refusal A refusal with code `methodAlreadySaved` for a saving beside a saved
     *                                 method; `pluginNotOffered` for a plugin not on offer or that saves no
     *                                 method; and each refusal of beginning a checkout.
     *
     * @throws \LogicException For a saving that saves nothing.
     */
    public function start(SaveMethodCheckoutRequest $request, Person $person, CheckoutMethodSaving $saving): StartedCheckout|Refusal
    {
        if (! $saving->saves()) {
            throw new \LogicException('A checkout that charges nothing saves a method.');
        }
        $plugin = $this->offers->offeredAs($request->pluginId());
        if ($plugin === null || ! PaymentPluginOffers::savesMethod($plugin)) {
            return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay is not offered for saving a payment method now.', 'The plugin is not a payment plugin on offer that saves a method: read listPaymentPlugins.', ['pluginId' => 'This is not a plugin on offer that saves a method.']);
        }
        if ($saving === CheckoutMethodSaving::Save && $this->methods->savedFor($person) !== null) {
            return new Refusal(RefusalCode::MethodAlreadySaved, 'A payment method is saved already. Replace it instead.', 'The person has a saved method: replace it with replacePaymentMethod, which asks a reauthentication (PAY-46).');
        }
        $own = in_array(Relationship::Own, $this->reach->reachedThrough(Caller::of($request), Permission::MoneyPaymentMethodChange, $person), true);
        $startedBy = $this->callers->personOf($request);

        return $this->checkouts->begin(new CheckoutBeginning(
            $person,
            [],
            $plugin,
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
