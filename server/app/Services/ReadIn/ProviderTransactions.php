<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\Capabilities\PaymentTransaction;
use App\Models\Integrations\PluginRecord;
use App\Models\ReadIn\ProviderTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * The charges and refunds the payment companies made, read in one by one (docs/design.md PAY-14, P7): each
 * written once, through the audit path, and never changed. A transaction reported again, however often and
 * whatever it says the second time, is the one already written, and nothing is written for it; where it
 * now differs in its type, its charge, its currency, its amount or its moment, the row is kept as it was,
 * and one warning for the page counts how many differed. The comparison with the ledger reads the row as
 * it was first written, so it sees what the company first reported. Nothing here writes to the ledger, to a charge,
 * to a refund order or to a person, and nobody's standing changes.
 *
 * Two writes of one page at once are kept apart by the reading's run lock; where they meet all the same,
 * the unique key on the plugin and the company's id is the last guard: each row is written under a
 * savepoint, in the order of the company's ids so two writers never wait on each other in a circle, and a
 * row the other wrote first is taken as already written.
 */
final readonly class ProviderTransactions
{
    /** The most company ids asked about in one statement. */
    private const int BATCH = 1_000;

    /** The format a moment is compared in: seconds and microseconds. */
    private const string MOMENT = 'U.u';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each page. Its default connection is asked at each call.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
    ) {}

    /**
     * Write each of a page of transactions a plugin reported where it is not written already, in one
     * transaction for the page. A transaction listed twice on the page is the first one listed.
     *
     * @param  int  $pluginKey  The row key of the plugin that reported them.
     * @param  list<PaymentTransaction>  $transactions  The transactions, as the plugin reported them.
     * @return int How many were written.
     */
    public function recordAll(int $pluginKey, array $transactions): int
    {
        $byReference = [];
        $differed = 0;
        foreach ($transactions as $transaction) {
            $first = $byReference[$transaction->providerReference] ?? null;
            if ($first === null) {
                $byReference[$transaction->providerReference] = $transaction;
            } elseif (self::differs($first, $transaction)) {
                $differed++;
            }
        }
        if ($byReference === []) {
            return 0;
        }
        ksort($byReference, SORT_STRING);

        $written = 0;
        $this->connections->connection()->transaction(function () use ($pluginKey, $byReference, &$written, &$differed): void {
            $onFile = $this->onFile($pluginKey, array_map(strval(...), array_keys($byReference)));
            foreach ($byReference as $reference => $transaction) {
                $row = $onFile[(string) $reference] ?? null;
                if ($row === null) {
                    $row = $this->write($pluginKey, $transaction);
                    if ($row === null) {
                        $written++;

                        continue;
                    }
                }
                if (self::differsFromRow($row, $transaction)) {
                    $differed++;
                }
            }
        });
        if ($differed > 0) {
            $this->log->warning('Transactions a payment plugin reported again differ from what was written of them, which is kept as it was', ['plugin' => $this->pluginName($pluginKey), 'differed' => $differed]);
        }

        return $written;
    }

    /**
     * How many transactions of a plugin were read.
     *
     * @param  int  $pluginKey  The plugin's row key.
     */
    public function countOf(int $pluginKey): int
    {
        return ProviderTransaction::query()->where('plugin_id', $pluginKey)->count();
    }

    /**
     * A transaction of a plugin, by the payment company's own id for it; null where none was read.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $providerReference  The company's id for it.
     */
    public function find(int $pluginKey, string $providerReference): ?ProviderTransaction
    {
        return ProviderTransaction::query()->where('plugin_id', $pluginKey)->where('provider_reference', $providerReference)->first();
    }

    /**
     * Write one transaction under a savepoint; where another write put the same one on file first, the
     * row it wrote.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  PaymentTransaction  $transaction  The transaction.
     * @return ?ProviderTransaction Null where it was written here; the row on file where it was there first.
     *
     * @throws \LogicException When the unique key refused it and no row is on file, which cannot be.
     */
    private function write(int $pluginKey, PaymentTransaction $transaction): ?ProviderTransaction
    {
        try {
            $this->connections->connection()->transaction(static function () use ($pluginKey, $transaction): void {
                (new ProviderTransaction([
                    'plugin_id' => $pluginKey,
                    'provider_reference' => $transaction->providerReference,
                    'type' => $transaction->type,
                    'charge_provider_reference' => $transaction->chargeProviderReference,
                    'currency' => $transaction->amount->currency,
                    'amount' => $transaction->amount->amount,
                    'happened_at' => CarbonImmutable::instance($transaction->at)->utc(),
                ]))->save();
            });

            return null;
        } catch (UniqueConstraintViolationException) {
            return $this->find($pluginKey, $transaction->providerReference)
                ?? throw new \LogicException('A transaction the unique key refused is not on file.');
        }
    }

    /**
     * The transactions of a plugin already on file among some company ids.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  list<string>  $references  The company's ids.
     * @return array<string, ProviderTransaction> By the company's id.
     */
    private function onFile(int $pluginKey, array $references): array
    {
        $found = [];
        foreach (array_chunk($references, self::BATCH) as $batch) {
            foreach (ProviderTransaction::query()->where('plugin_id', $pluginKey)->whereIn('provider_reference', $batch)->get() as $row) {
                $found[$row->provider_reference] = $row;
            }
        }

        return $found;
    }

    /**
     * Whether a transaction reported again differs from the row written of it.
     *
     * @param  ProviderTransaction  $row  The row.
     * @param  PaymentTransaction  $transaction  The transaction, as now reported.
     */
    private static function differsFromRow(ProviderTransaction $row, PaymentTransaction $transaction): bool
    {
        return $row->type !== $transaction->type
            || $row->charge_provider_reference !== $transaction->chargeProviderReference
            || $row->currency !== $transaction->amount->currency
            || $row->amount !== $transaction->amount->amount
            || $row->happened_at->format(self::MOMENT) !== CarbonImmutable::instance($transaction->at)->format(self::MOMENT);
    }

    /**
     * Whether two reports of one transaction differ.
     *
     * @param  PaymentTransaction  $one  One.
     * @param  PaymentTransaction  $other  The other.
     */
    private static function differs(PaymentTransaction $one, PaymentTransaction $other): bool
    {
        return $one->type !== $other->type
            || $one->chargeProviderReference !== $other->chargeProviderReference
            || $one->amount->currency !== $other->amount->currency
            || $one->amount->amount !== $other->amount->amount
            || $one->at->format(self::MOMENT) !== $other->at->format(self::MOMENT);
    }

    /**
     * A plugin's name, for the log; its row key where its row is not there.
     *
     * @param  int  $pluginKey  The plugin's row key.
     */
    private function pluginName(int $pluginKey): string
    {
        $name = PluginRecord::query()->whereKey($pluginKey)->value('name');

        return is_string($name) ? $name : (string) $pluginKey;
    }
}
