<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Contracts\Capabilities\AccountingPayee;
use App\Contracts\Capabilities\AccountingPosted;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Accounting\AccountingPayeeType;
use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\WorkingTable;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * The postings to the books and the books' ids of people (PAY-15, QBO-3, QBO-4, QBO-10):
 * the one store of the working tables `accounting_postings` and `accounting_payees`. A posting is made the
 * first time its record is tried, and keeps where it stands, its tries, its last fault and what the books
 * made of it. Nothing else writes either table.
 */
final readonly class AccountingPostings implements PersonReferenceHolder
{
    /** The longest wait before a failed posting is tried again, in seconds: a day. */
    public const int LONGEST_WAIT_SECONDS = 86_400;

    /** The first wait before a failed posting is tried again, in seconds; it doubles at each try. */
    public const int FIRST_WAIT_SECONDS = 300;

    /**
     * @param  WorkingStore  $working  Writes the tables.
     * @param  PublicIdGenerator  $ids  Makes a posting's id.
     * @param  ClockInterface  $clock  The time.
     * @param  CursorPager  $pager  Pages a list.
     * @param  ConnectionResolverInterface  $connections  The transaction a posting and its people's ids are kept in.
     */
    public function __construct(
        private WorkingStore $working,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private CursorPager $pager,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The posting of a record at a plugin, made waiting where there is none.
     *
     * @param  int  $pluginKey  The accounting plugin's row key.
     * @param  AccountingRecordType  $type  What the record is.
     * @param  string  $recordId  This system's id of it.
     * @param  string  $day  Its day.
     * @param  string  $currency  Its currency.
     * @param  int  $amount  What it moved, in minor units.
     * @param  ?int  $personKey  The person it is of.
     * @param  ?string  $paymentPlugin  The payment plugin its money went through.
     */
    public function ensure(int $pluginKey, AccountingRecordType $type, string $recordId, string $day, string $currency, int $amount, ?int $personKey, ?string $paymentPlugin): AccountingPostingRow
    {
        $found = $this->forRecord($pluginKey, $type, $recordId);
        if ($found !== null) {
            return $found;
        }
        $now = CarbonImmutable::instance($this->clock->now());
        $publicId = $this->ids->next()->value;
        $this->working->write(WorkingTable::AccountingPostings, static fn (Builder $table): int => $table->insertOrIgnore([
            'public_id' => $publicId,
            'plugin_id' => $pluginKey,
            'record_type' => $type->value,
            'record_id' => $recordId,
            'day' => $day,
            'currency' => $currency,
            'amount' => $amount,
            'person_id' => $personKey,
            'payment_plugin' => $paymentPlugin,
            'state' => AccountingPostingState::Waiting->value,
            'tries' => 0,
            'request_id' => $publicId,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return $this->forRecord($pluginKey, $type, $recordId) ?? throw new \LogicException('A posting just made is not found.');
    }

    /**
     * The posting of a record at a plugin; null where none was made.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  AccountingRecordType  $type  What the record is.
     * @param  string  $recordId  This system's id of it.
     */
    public function forRecord(int $pluginKey, AccountingRecordType $type, string $recordId): ?AccountingPostingRow
    {
        $row = $this->table()->where('plugin_id', $pluginKey)->where('record_type', $type->value)->where('record_id', $recordId)->first();

        return $row === null ? null : AccountingPostingRow::of($row);
    }

    /**
     * A posting by its id; null where there is none.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?AccountingPostingRow
    {
        $row = $this->table()->where('public_id', $publicId)->first();

        return $row === null ? null : AccountingPostingRow::of($row);
    }

    /**
     * The postings of a plugin that failed and whose time to try again has come, the oldest first.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  int  $limit  The most.
     * @return list<AccountingPostingRow>
     */
    public function due(int $pluginKey, int $limit): array
    {
        $now = CarbonImmutable::instance($this->clock->now());
        $rows = $this->table()->where('plugin_id', $pluginKey)
            ->where(static fn (Builder $query): Builder => $query->where('state', AccountingPostingState::Waiting->value)
                ->orWhere(static fn (Builder $failed): Builder => $failed->where('state', AccountingPostingState::Failed->value)->where('next_try_at', '<=', $now)))
            ->orderBy('id')->limit($limit)->get();

        return array_values(array_map(AccountingPostingRow::of(...), $rows->all()));
    }

    /**
     * How many postings of a plugin wait or failed, which holds the plugin on (INT-15).
     *
     * @param  int  $pluginKey  The plugin's row key.
     */
    public function unsettledCount(int $pluginKey): int
    {
        return $this->table()->where('plugin_id', $pluginKey)->whereIn('state', [AccountingPostingState::Waiting->value, AccountingPostingState::Failed->value, AccountingPostingState::NeedsPerson->value, AccountingPostingState::SwitchOff->value])->count();
    }

    /**
     * Hold the queued sales, refunds and payouts of each payment company whose switch is off now, and let those
     * of each company whose switch is on again wait once more (QBO-8): a company's sales are posted only while
     * its switch is on. Money taken by hand, and a sale read in, is no company's sale here.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  list<string>  $postingSales  The payment plugins whose switch is on now, by name.
     */
    public function followSwitches(int $pluginKey, array $postingSales): void
    {
        $types = [AccountingRecordType::Payment->value, AccountingRecordType::Refund->value, AccountingRecordType::Payout->value];
        $this->working->write(WorkingTable::AccountingPostings, static fn (Builder $table): int => $table->where('plugin_id', $pluginKey)->whereIn('record_type', $types)
            ->whereIn('state', [AccountingPostingState::Waiting->value, AccountingPostingState::Failed->value])->whereNotNull('payment_plugin')
            ->whereNotIn('payment_plugin', $postingSales)->update(['state' => AccountingPostingState::SwitchOff->value, 'next_try_at' => null]));
        if ($postingSales !== []) {
            $this->working->write(WorkingTable::AccountingPostings, static fn (Builder $table): int => $table->where('plugin_id', $pluginKey)->where('state', AccountingPostingState::SwitchOff->value)
                ->whereIn('payment_plugin', $postingSales)->update(['state' => AccountingPostingState::Waiting->value]));
        }
    }

    /**
     * The query of the postings, for a list.
     */
    public function table(): Builder
    {
        return $this->working->table(WorkingTable::AccountingPostings);
    }

    /**
     * Mark a posting posted, with what the books made of it, and keep the people's ids it made or found.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @param  AccountingPosted  $posted  What the books hold.
     * @param  string  $company  The books' id of the company it was posted to, by which the people's ids are kept.
     */
    public function posted(AccountingPostingRow $posting, AccountingPosted $posted, string $company = ''): void
    {
        $now = CarbonImmutable::instance($this->clock->now());
        // A posting marked posted without the people's ids the books made would lose them, so both are kept in
        // one transaction.
        $this->connections->connection()->transaction(function () use ($posting, $posted, $company, $now): void {
            foreach ($posted->payees as $payee) {
                $this->keepPayee($posting->pluginKey, $company, $payee);
            }
            $this->markPosted($posting, $posted, $now);
        });
    }

    /**
     * Mark a posting posted.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @param  AccountingPosted  $posted  What the books hold.
     * @param  CarbonImmutable  $now  The moment.
     */
    private function markPosted(AccountingPostingRow $posting, AccountingPosted $posted, CarbonImmutable $now): void
    {
        $this->update($posting, [
            'state' => AccountingPostingState::Posted->value,
            'tries' => $posting->tries + 1,
            'next_try_at' => null,
            'last_fault_code' => null,
            'last_fault_words' => null,
            'external_type' => $posted->externalType === '' ? null : $posted->externalType,
            'external_id' => $posted->externalId === '' ? null : $posted->externalId,
            'external_link' => $posted->externalLink,
            'doc_number' => $posted->docNumber,
            'posted_at' => $now,
        ]);
    }

    /**
     * Mark a posting refused: failed and tried again after a wait that doubles at each try, or waiting for a
     * person, or deleted in the books.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @param  AccountingPostingState  $state  Failed, needs a person, or deleted there.
     * @param  RefusalCode  $code  The refusal's code.
     * @param  string  $words  The refusal, in the books' words.
     */
    public function refused(AccountingPostingRow $posting, AccountingPostingState $state, RefusalCode $code, string $words): void
    {
        $tries = $posting->tries + 1;
        $wait = min(self::LONGEST_WAIT_SECONDS, self::FIRST_WAIT_SECONDS * (2 ** min(20, $tries - 1)));
        $this->update($posting, [
            'state' => $state->value,
            'tries' => $tries,
            'next_try_at' => $state === AccountingPostingState::Failed ? CarbonImmutable::instance($this->clock->now())->addSeconds($wait) : null,
            'last_fault_code' => $code->value,
            'last_fault_words' => mb_substr($words, 0, 2000),
        ]);
    }

    /**
     * Put a posting back to wait, for Retry or Post again, so the next run tries it at once. Post again is a new
     * attempt with a request id of its own, so the books do not answer it with the object that was deleted;
     * Retry keeps the request id, so a lost answer is answered again.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @param  bool  $newAttempt  Whether it is a new attempt, as Post again is.
     */
    public function again(AccountingPostingRow $posting, bool $newAttempt = false): void
    {
        $columns = ['state' => AccountingPostingState::Waiting->value, 'next_try_at' => null, 'external_type' => null, 'external_id' => null, 'external_link' => null, 'posted_at' => null];
        if ($newAttempt) {
            $columns['request_id'] = $this->ids->next()->value;
        }
        $this->update($posting, $columns);
    }

    /**
     * The books' ids of a person, by type, at a plugin's company.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $company  The books' id of the company.
     * @param  int  $personKey  The person's row key.
     * @return array<string, array{reference: string, name: string}> By {@see AccountingPayeeType} value.
     */
    public function payeesOf(int $pluginKey, string $company, int $personKey): array
    {
        $payees = [];
        foreach ($this->working->table(WorkingTable::AccountingPayees)->where('plugin_id', $pluginKey)->where('company', $company)->where('person_id', $personKey)->get() as $row) {
            $payees[(string) $row->type] = ['reference' => (string) $row->reference, 'name' => (string) $row->name];
        }

        return $payees;
    }

    /**
     * The books' id each posting posts to (QBO-3, QBO-4): its person's customer or vendor, as its record's type
     * names ({@see AccountingRecordType::payeeType()}), at the posting's plugin, the one kept last where the
     * plugin kept one at more than one company. By posting key; none for a posting with no person, or whose
     * person has no such id yet.
     *
     * @param  list<AccountingPostingRow>  $postings  The postings.
     * @return array<int, array{pluginKey: int, type: AccountingPayeeType, reference: string, name: string}>
     */
    public function payeesOfPostings(array $postings): array
    {
        $people = array_values(array_unique(array_filter(array_map(static fn (AccountingPostingRow $posting): ?int => $posting->personKey, $postings))));
        if ($people === []) {
            return [];
        }
        $kept = [];
        foreach ($this->working->table(WorkingTable::AccountingPayees)->whereIn('person_id', $people)->orderBy('updated_at')->orderBy('id')->get() as $row) {
            $kept[(int) $row->plugin_id.':'.(int) $row->person_id.':'.(string) $row->type] = ['reference' => (string) $row->reference, 'name' => (string) $row->name];
        }
        $payees = [];
        foreach ($postings as $posting) {
            $type = $posting->recordType->payeeType();
            $payee = $type === null || $posting->personKey === null ? null : ($kept[$posting->pluginKey.':'.$posting->personKey.':'.$type->value] ?? null);
            if ($type !== null && $payee !== null) {
                $payees[$posting->key] = ['pluginKey' => $posting->pluginKey, 'type' => $type, 'reference' => $payee['reference'], 'name' => $payee['name']];
            }
        }

        return $payees;
    }

    /**
     * The books' ids of a person at every plugin, the oldest first.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<object{plugin_id: int, type: string, reference: string, name: string}>
     */
    public function payeesOfPerson(int $personKey): array
    {
        /** @var list<object{plugin_id: int, type: string, reference: string, name: string}> */
        return array_values($this->working->table(WorkingTable::AccountingPayees)->where('person_id', $personKey)->orderBy('id')->get()->all());
    }

    /**
     * Keep the books' id of a person, in place of any of that type.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $company  The books' id of the company.
     * @param  AccountingPayee  $payee  The id, by the person's public id.
     */
    public function keepPayee(int $pluginKey, string $company, AccountingPayee $payee): void
    {
        $person = Person::query()->where('public_id', $payee->personId)->value('id');
        if ($person === null) {
            return;
        }
        $holder = $this->payeeHolder($pluginKey, $company, $payee->type, $payee->reference);
        if ($holder !== null && $holder !== (int) $person) {
            // One id of a company is one person's: another's is never taken over by a posting.
            return;
        }
        $this->keepPayeeOf($pluginKey, $company, (int) $person, $payee->type, $payee->reference, $payee->name);
    }

    /**
     * A person's row key by their public id; null where none.
     *
     * @param  string  $publicId  The person's public id.
     */
    public function personKeyOf(string $publicId): ?int
    {
        $key = Person::query()->where('public_id', $publicId)->value('id');

        return $key === null ? null : (int) $key;
    }

    /**
     * The person a company's id of a type is kept for; null for none.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $company  The books' id of the company.
     * @param  AccountingPayeeType  $type  Customer or vendor.
     * @param  string  $reference  The books' id.
     */
    public function payeeHolder(int $pluginKey, string $company, AccountingPayeeType $type, string $reference): ?int
    {
        $person = $this->working->table(WorkingTable::AccountingPayees)->where('plugin_id', $pluginKey)->where('company', $company)->where('type', $type->value)->where('reference', $reference)->value('person_id');

        return $person === null ? null : (int) $person;
    }

    /**
     * Keep the books' id of a person by the person's row key, in place of any of that type.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $company  The books' id of the company.
     * @param  int  $personKey  The person's row key.
     * @param  AccountingPayeeType  $type  Customer or vendor.
     * @param  string  $reference  The books' id, which no other person holds at that company (unique in the table).
     * @param  string  $name  The name the books show.
     * @return bool Whether it was kept; false where another person holds the id, as a write at the same moment may have made it.
     */
    public function keepPayeeOf(int $pluginKey, string $company, int $personKey, AccountingPayeeType $type, string $reference, string $name): bool
    {
        $now = CarbonImmutable::instance($this->clock->now());
        try {
            // Its own savepoint, so a unique violation leaves the caller's transaction usable.
            $this->connections->connection()->transaction(fn (): int => $this->working->write(WorkingTable::AccountingPayees, static fn (Builder $table): int => $table->upsert(
                [['plugin_id' => $pluginKey, 'company' => $company, 'person_id' => $personKey, 'type' => $type->value, 'reference' => $reference, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]],
                ['plugin_id', 'person_id', 'company', 'type'],
                ['reference', 'name', 'updated_at'],
            )));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * One page of the postings, the newest first, filtered.
     *
     * @param  PageRequest  $page  The page.
     * @param  ?AccountingPostingState  $state  Only this state.
     * @param  ?AccountingRecordType  $type  Only records of this type.
     * @param  ?string  $recordId  Only this record.
     * @param  ?int  $personKey  Only this person's.
     * @return Page<AccountingPostingRow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?AccountingPostingState $state, ?AccountingRecordType $type, ?string $recordId, ?int $personKey): Page|Refusal
    {
        $query = $this->table()->orderByDesc('id');
        if ($state !== null) {
            $query->where('state', $state->value);
        }
        if ($type !== null) {
            $query->where('record_type', $type->value);
        }
        if ($recordId !== null) {
            $query->where('record_id', $recordId);
        }
        if ($personKey !== null) {
            $query->where('person_id', $personKey);
        }
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_map(static fn (\stdClass $row): AccountingPostingRow => AccountingPostingRow::of($row), $found->items));
    }

    /**
     * The people some postings are of, by row key.
     *
     * @param  list<AccountingPostingRow>  $postings  The postings.
     * @return array<int, Person>
     */
    public function peopleOf(array $postings): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (AccountingPostingRow $posting): ?int => $posting->personKey, $postings))));
        $people = [];
        foreach ($keys === [] ? [] : Person::query()->whereIn('id', $keys)->get() as $person) {
            $people[$person->id] = $person;
        }

        return $people;
    }

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's postings and the books' ids of them to the person kept. An id of a type the
     * person kept already has at the plugin is let go: theirs is the one later postings refer to.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->working->statement(WorkingTable::AccountingPostings, 'UPDATE accounting_postings SET person_id = ? WHERE person_id = ?', [$merge->to->id, $merge->from->id]);
        $this->working->statement(WorkingTable::AccountingPayees, 'DELETE FROM accounting_payees AS merged WHERE merged.person_id = ? AND EXISTS (SELECT 1 FROM accounting_payees AS kept WHERE kept.person_id = ? AND kept.plugin_id = merged.plugin_id AND kept.company = merged.company AND kept.type = merged.type)', [$merge->from->id, $merge->to->id]);
        $this->working->statement(WorkingTable::AccountingPayees, 'UPDATE accounting_payees SET person_id = ? WHERE person_id = ?', [$merge->to->id, $merge->from->id]);
    }

    /**
     * Change a posting's columns.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     * @param  array<string, mixed>  $columns  The new values.
     */
    private function update(AccountingPostingRow $posting, array $columns): void
    {
        $columns['updated_at'] = CarbonImmutable::instance($this->clock->now());
        $this->working->write(WorkingTable::AccountingPostings, static fn (Builder $table): int => $table->where('id', $posting->key)->update($columns));
    }
}
