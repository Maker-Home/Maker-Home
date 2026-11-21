<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Support\Payments\PaymentsSettings;

/**
 * What a purchase's checkout offers (docs/design.md PAY-4): a purchase is reached by its secret and is always
 * the buyer's own, so one that saves the card entered asks the recurring column and any other the column of
 * single payments, which its read says as `checkoutUse`; a checkout at a plugin the column does not name is
 * refused in the customer's words and nothing is begun. Money moves, so each rule has its test.
 */
final class PurchaseCheckoutUseTest extends PurchasesTestCase
{
    public function test_a_purchase_that_saves_the_card_asks_the_recurring_column_and_another_the_single_one(): void
    {
        $saving = $this->purchases->made([2000], savesMethod: true);
        $seat = $this->purchases->made([2000]);
        $this->read($saving)->assertStatus(200)->assertJsonPath('checkoutUse', 'recurringCharges');
        $this->read($seat)->assertStatus(200)->assertJsonPath('checkoutUse', 'singlePayments');
        $this->matrix([], [$this->plugin->id->value]);

        $this->startCheckout($saving)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', 'Online payment isn\'t set up yet.');
        $this->startCheckout($seat)->assertStatus(201);
        $this->matrix([$this->plugin->id->value], []);
        $this->startCheckout($this->purchases->made([2000]))->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->startCheckout($saving)->assertStatus(201);
    }

    /**
     * Give the customer columns.
     *
     * @param  list<string>  $recurring  The recurring column's ids.
     * @param  list<string>  $single  The single payments column's ids.
     */
    private function matrix(array $recurring, array $single): void
    {
        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => $recurring, 'singlePayments' => $single, 'adminCharges' => []]);
    }
}
