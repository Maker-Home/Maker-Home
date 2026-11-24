<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;

/**
 * The words the reauthentication's page gives an order to pay credit out (docs/design.md SEC-59, SEC-10, R129):
 * its amount, its payer and how it is paid, for a person who may confirm that order and may be given its
 * payer's name and money. For anyone else, and for an id that names no order, there are none, so the page
 * names the order by its id either way ({@see ReauthenticationWords}).
 */
final readonly class PayoutReauthenticationWords
{
    /**
     * @param  LedgerReader  $reader  The order and its words.
     * @param  PermissionAnswer  $permissions  Whether the person may confirm the order.
     * @param  PayerSight  $sight  Whether they may be given its payer.
     */
    public function __construct(
        private LedgerReader $reader,
        private PermissionAnswer $permissions,
        private PayerSight $sight,
    ) {}

    /**
     * The words of an order for the person a reauthentication is for; null to name it by its id.
     *
     * @param  string  $orderId  The id the reauthentication names.
     * @param  Caller  $caller  The person the reauthentication is for.
     */
    public function words(string $orderId, Caller $caller): ?string
    {
        $order = $this->reader->payoutOrder($orderId);
        $payerId = $order === null ? null : $this->reader->personId($order->payer_person_id);
        if ($order === null || $payerId === null || $this->permissions->forRecord($caller, Permission::MoneyCreditPayoutOrderConfirm, $order) !== true || ! $this->sight->shows($caller, $payerId)) {
            return null;
        }

        return $this->reader->payoutWords($order);
    }
}
