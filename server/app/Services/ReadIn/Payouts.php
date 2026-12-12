<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\NamedLock;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Models\ReadIn\Payout;
use App\Models\ReadIn\PayoutItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The payouts read from the payment companies (docs/design.md PAY-14, PAY-51, P7): each written once, with
 * the charges it carried, through the audit path, and never changed. A payout reported again, however
 * often, is the one already written, whatever it says the second time. Nothing here writes to the ledger,
 * and which payment here a charge was is worked out when asked, never kept.
 */
final readonly class Payouts
{
    /** How long a write waits for another write of the same payout, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each payout. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Keeps two writes of one payout apart.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
    ) {}

    /**
     * Write a payout a plugin reported, with the charges it carried, where it is not written already.
     *
     * @param  int  $pluginKey  The row key of the plugin that reported it.
     * @param  PaymentSettlement  $settlement  The payout, as the plugin reported it.
     * @return ?Payout The payout written; null where it was written already, and nothing was.
     *
     * @throws \RuntimeException When another write of the same payout holds its lock past the wait.
     */
    public function record(int $pluginKey, PaymentSettlement $settlement): ?Payout
    {
        return $this->connections->connection()->transaction(function () use ($pluginKey, $settlement): ?Payout {
            if (! $this->locks->acquireForTransaction('readIn.payout.'.$pluginKey.'.'.hash('sha256', $settlement->providerReference), self::LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another write of this payout is still at work.');
            }
            if ($this->find($pluginKey, $settlement->providerReference) !== null) {
                return null;
            }
            $payout = new Payout([
                'plugin_id' => $pluginKey,
                'provider_reference' => $settlement->providerReference,
                'paid_out_at' => CarbonImmutable::instance($settlement->paidOutAt)->utc(),
                'currency' => $settlement->net->currency,
                'gross' => $settlement->gross->amount,
                'returned' => $settlement->returned === null ? 0 : $settlement->returned->amount,
                'fees' => $settlement->fees->amount,
                'adjustments' => $settlement->adjustments === null ? 0 : $settlement->adjustments->amount,
                'net' => $settlement->net->amount,
            ]);
            $payout->save();
            $position = 0;
            $written = [];
            foreach ($settlement->items as $item) {
                $key = $item->type->value.':'.$item->providerReference;
                if (isset($written[$key])) {
                    continue;
                }
                $written[$key] = true;
                (new PayoutItem([
                    'payout_id' => $payout->id,
                    'position' => $position++,
                    'provider_reference' => $item->providerReference,
                    'type' => $item->type,
                    'amount' => $item->amount->amount,
                    'fee' => $item->fee->amount,
                ]))->save();
            }
            // A plugin that reads no items names the charges alone, each a payment with no amount.
            foreach (array_values(array_unique($settlement->chargeProviderReferences)) as $charge) {
                if (isset($written[PaymentSettlementItemType::Payment->value.':'.$charge])) {
                    continue;
                }
                $written[PaymentSettlementItemType::Payment->value.':'.$charge] = true;
                (new PayoutItem([
                    'payout_id' => $payout->id,
                    'position' => $position++,
                    'provider_reference' => $charge,
                    'type' => PaymentSettlementItemType::Payment,
                ]))->save();
            }

            return $payout;
        });
    }

    /**
     * A payout of a plugin, by the payment company's own id for it; null where none was read.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $providerReference  The company's id for the payout.
     */
    public function find(int $pluginKey, string $providerReference): ?Payout
    {
        return Payout::query()->where('plugin_id', $pluginKey)->where('provider_reference', $providerReference)->first();
    }

    /**
     * The company's ids for the charges a payout carried, in the plugin's order.
     *
     * @param  Payout  $payout  The payout.
     * @return list<string>
     */
    public function chargesOf(Payout $payout): array
    {
        /** @var list<string> */
        return PayoutItem::query()->where('payout_id', $payout->id)->where('type', PaymentSettlementItemType::Payment->value)->orderBy('position')->pluck('provider_reference')->all();
    }

    /**
     * A payout's items, in the plugin's order (INT-18).
     *
     * @param  Payout  $payout  The payout.
     * @return list<PayoutItem>
     */
    public function itemsOf(Payout $payout): array
    {
        return array_values(PayoutItem::query()->where('payout_id', $payout->id)->orderBy('position')->get()->all());
    }

    /**
     * How many payouts of a plugin were read.
     *
     * @param  int  $pluginKey  The plugin's row key.
     */
    public function countOf(int $pluginKey): int
    {
        return Payout::query()->where('plugin_id', $pluginKey)->count();
    }
}
