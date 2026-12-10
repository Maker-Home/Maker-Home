<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\AccountingBalance;
use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\AccountingFeedEntry;
use App\Contracts\Capabilities\AccountingPayee;
use App\Contracts\Capabilities\AccountingPosted;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Contracts\Capabilities\AccountingVoided;
use App\Contracts\Capabilities\OAuthConnector;
use App\Contracts\Capabilities\OAuthReturn;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Accounting\AccountingPayeeType;
use App\Enums\Accounting\AccountingRecordType;
use App\Support\Refusal;

/**
 * The fake accounting plugin (docs/design.md PAY-15, INT-5): posts to {@see FakeBooks}. It finds an
 * earlier try's object by the record's reference before it makes one, takes back a void's object or counts
 * one already gone as done, makes a customer of a payer or a vendor of a person paid at their first posting
 * and refers to it after, and answers the refusal a test lines up for a record.
 */
final readonly class FakeAccountingExporterPlugin implements AccountingExporterInterface, OAuthConnector, PluginFactReporter
{
    /**
     * @param  FakeBooks  $books  The books.
     */
    public function __construct(private FakeBooks $books) {}

    /**
     * Always ready.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake books are open.');
    }

    /**
     * The books' scope.
     */
    #[\Override]
    public function scope(): AccountingScope
    {
        return $this->books->scope;
    }

    /**
     * Post one record.
     *
     * @param  AccountingRecord  $record  The record.
     */
    #[\Override]
    public function post(AccountingRecord $record): AccountingPosted|Refusal
    {
        $this->books->tries[] = $record->requestKey();
        $refusal = $this->books->refusals[$record->reference] ?? null;
        if ($refusal !== null) {
            unset($this->books->refusals[$record->reference]);

            return $refusal;
        }
        if ($record->type->voided() !== null) {
            if ($record->voids !== null) {
                $this->books->delete($record->voids->externalId);
            }

            return new AccountingPosted('', '');
        }
        $found = $this->books->idOf($record->reference);
        if ($found === null) {
            $found = 'fb-'.(++$this->books->made);
            $this->books->objects[$found] = $record;
        }
        $payees = [];
        if ($record->party !== null) {
            $type = $record->type === AccountingRecordType::InstructorPayment ? AccountingPayeeType::Vendor : AccountingPayeeType::Customer;
            $key = $type->value.':'.$record->party->personId;
            $this->books->payees[$key] ??= ($record->party->reference($type) ?? $type->value.'-'.(count($this->books->payees) + 1));
            $payees[] = new AccountingPayee($record->party->personId, $type, $this->books->payees[$key], $record->party->name);
        }

        return new AccountingPosted('fakeObject', $found, 'https://books.example/'.$found, substr(hash('sha256', $record->reference), 0, 20), $payees);
    }

    /**
     * Whether an object is still in the books.
     *
     * @param  AccountingVoided  $posted  The object.
     */
    #[\Override]
    public function stillThere(AccountingVoided $posted): bool
    {
        return isset($this->books->objects[$posted->externalId]);
    }

    /**
     * What the books' feed holds of a company over a period.
     *
     * @param  string  $paymentPlugin  The payment plugin's name.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<AccountingFeedEntry>
     */
    #[\Override]
    public function feed(string $paymentPlugin, string $from, string $to): array
    {
        return array_values(array_filter($this->books->feed, static fn (AccountingFeedEntry $entry): bool => $entry->day >= $from && $entry->day <= $to));
    }

    /**
     * The clearing accounts' balances.
     *
     * @return list<AccountingBalance>
     */
    #[\Override]
    public function balances(): array
    {
        return $this->books->balances;
    }

    /**
     * The fake company's address.
     *
     * @param  string  $state  The state.
     * @param  string  $returnAddress  The return address.
     */
    #[\Override]
    public function authorizationAddress(string $state, string $returnAddress): string
    {
        return 'https://books.example/authorize?state='.$state;
    }

    /**
     * Connected.
     *
     * @param  OAuthReturn  $returned  What came back.
     */
    #[\Override]
    public function finishConnection(OAuthReturn $returned): true
    {
        $this->books->connected = true;

        return true;
    }

    /**
     * Nothing to renew.
     */
    #[\Override]
    public function renewConnection(): true
    {
        return true;
    }

    /**
     * Disconnected.
     */
    #[\Override]
    public function disconnect(): true
    {
        $this->books->connected = false;

        return true;
    }

    /**
     * Whether the books say it is connected.
     */
    #[\Override]
    public function connected(): bool
    {
        return $this->books->connected;
    }

    /**
     * Nothing to say of itself.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        return [];
    }

    /**
     * No problems.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }
}
