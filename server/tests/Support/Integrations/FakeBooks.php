<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\AccountingBalance;
use App\Contracts\Capabilities\AccountingFeedEntry;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Support\Refusal;

/**
 * The books the fake accounting plugin posts to, kept in memory for a test (docs/design.md PAY-15): what is
 * in them by id, each with the record it was made from, what a test tells them to refuse, which objects were
 * deleted there, and the scope, feed and balances a test sets. A test swaps one in, so every hand-out of the
 * plugin reaches the same books.
 */
final class FakeBooks
{
    /** @var array<string, AccountingRecord> What they hold, by the books' id. */
    public array $objects = [];

    /** @var list<string> Every try's key, in order: the posting's id. */
    public array $tries = [];

    /** @var array<string, Refusal> The refusal the next post of a record answers, by the record's reference, once. */
    public array $refusals = [];

    /** @var array<string, string> The ids the books gave people, by `<type>:<person id>`. */
    public array $payees = [];

    /** Whose sales are posted. */
    public AccountingScope $scope;

    /** @var list<AccountingFeedEntry> What a payment company's own connection wrote. */
    public array $feed = [];

    /** @var list<AccountingBalance> The clearing accounts' balances. */
    public array $balances = [];

    /** How many objects were made. */
    public int $made = 0;

    /** Whether the plugin is connected, for a test whose manifest says it connects by OAuth. */
    public bool $connected = true;

    /**
     * Empty books, posting no company's sales.
     */
    public function __construct()
    {
        $this->scope = new AccountingScope;
    }

    /**
     * The object made from a record by its reference; null where none is.
     *
     * @param  string  $reference  This system's reference for the record.
     */
    public function idOf(string $reference): ?string
    {
        foreach ($this->objects as $id => $record) {
            if ($record->referenceId === $reference) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * Delete an object, as a person would in the books.
     *
     * @param  string  $id  Its id.
     */
    public function delete(string $id): void
    {
        unset($this->objects[$id]);
    }
}
