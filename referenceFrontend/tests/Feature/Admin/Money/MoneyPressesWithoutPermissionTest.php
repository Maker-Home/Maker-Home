<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Support\Kit\NoPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;

/**
 * Every press of the money screens that sends one call, posted by a person known not to be allowed it
 * (docs/codingStandards.md, Pages: a press posted without its permission is answered as its disabled control
 * would be): nothing goes to the API, and the press goes back with the kit's words for a disabled control.
 * The server still refuses what the person may not do; this answers the press before any call is made.
 */
final class MoneyPressesWithoutPermissionTest extends AdminScreenTestCase
{
    /** An id the routes take. */
    private const string ID = '0190f001';

    /**
     * Each press: its method, its address and what the form sends.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function presses(): array
    {
        $id = self::ID;
        $tag = ['etag' => '"rDrawn"'];

        return [
            'order a refund' => ['POST', "/admin/payments/{$id}/refund-orders", ['amount' => '10.00', 'reason' => 'Asked']],
            'record a refund made outside' => ['POST', "/admin/payments/{$id}/external-refunds", ['amount' => '10.00']],
            'keep a payment as credit' => ['POST', "/admin/payments/{$id}/credit-release", [...$tag, 'reason' => 'Asked']],
            'match the charge' => ['POST', "/admin/payments/{$id}/provider-reference", [...$tag, 'providerReference' => 'ch_1']],
            'confirm a refund' => ['POST', "/admin/refund-orders/{$id}/confirmation", $tag],
            'settle a refund by hand' => ['POST', "/admin/refund-orders/{$id}/hand-settlement", [...$tag, 'outcome' => 'notGivenBack']],
            'settle a charge by hand' => ['POST', "/admin/charges/{$id}/hand-settlement", [...$tag, 'outcome' => 'notTaken']],
            'bill by invoice' => ['POST', "/admin/people/{$id}/billing/memberships/{$id}/by-invoice", $tag],
            'bill to the saved method' => ['POST', "/admin/people/{$id}/billing/memberships/{$id}/by-saved-method", $tag],
            'resume a held renewal' => ['POST', "/admin/people/{$id}/billing/memberships/{$id}/resume", $tag],
            'turn a plugin on for a use' => ['POST', '/admin/payment-settings/uses', [...$tag, 'matrix' => '{}', 'use' => 'cardPayments', 'pluginId' => 'sample', 'change' => 'add']],
            'order the plugins' => ['POST', '/admin/payment-settings/priorities', [...$tag, 'matrix' => '{}']],
            'choose where imported payments are refunded' => ['POST', '/admin/payment-settings/imported-payments', [...$tag, 'source' => 'Sample', 'pluginId' => 'sample']],
            'create a discount code' => ['POST', '/admin/discount-codes', ['words' => 'SPRING']],
            'change a discount code' => ['PATCH', "/admin/discount-codes/{$id}", [...$tag, 'words' => 'SPRING']],
            'end a discount code' => ['POST', "/admin/discount-codes/{$id}/end", $tag],
            'release a use of a code' => ['POST', "/admin/discount-codes/{$id}/claims/{$id}/release", []],
            'add a tax class' => ['POST', '/admin/taxes/classes', [...$tag, 'name' => 'Goods']],
            'edit a tax class' => ['POST', '/admin/taxes/classes/goods', [...$tag, 'name' => 'Goods']],
            'add a tax rate' => ['POST', '/admin/taxes/classes/goods/rates', ['name' => 'Sales tax', 'rate' => '6']],
            'put a type of line in a class' => ['POST', '/admin/taxes/line-types/materialsFee', [...$tag, 'taxClassKey' => 'goods']],
            'put an item in a class' => ['POST', "/admin/taxes/items/{$id}", [...$tag, 'taxClassKey' => 'goods']],
        ];
    }

    /**
     * @param  string  $method  The press's method.
     * @param  string  $url  Where it is posted.
     * @param  array<string, mixed>  $form  What it sends.
     */
    #[DataProvider('presses')]
    public function test_a_press_posted_without_its_permission_sends_nothing_and_says_so_in_the_kits_words(string $method, string $url, array $form): void
    {
        $this->signInHolding(['money.taxTable.view']);

        $response = $this->call($method, $url, $form);

        $response->assertStatus(303)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);
        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')), 'Nothing is sent.');
    }
}
