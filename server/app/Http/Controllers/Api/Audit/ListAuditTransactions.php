<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Audit;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Http\Requests\Audit\ListAuditTransactionsRequest;
use App\Http\Resources\Audit\AuditEntry;
use App\Http\Resources\Audit\AuditTransaction;
use App\Http\Resources\Audit\AuditTransactionList;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Services\Audit\AuditRecordNames;
use App\Services\Lists\DayRanges;
use App\Services\SignIn\PersonalTokenService;
use App\Support\Api\Caller;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditTransactionPage;
use App\Support\Audit\AuditTransactionView;
use App\Support\Refusal;
use App\Support\System\PermittedAuditReading;

/**
 * Read the audit trail by transaction (docs/design.md AUD-1, AUD-7): every entry one commit wrote is one
 * transaction, so one act that changed several records, a certification gained with its grant or an
 * invoice with its lines, is read as one, newest first. It takes the filters of `listAuditEntries`, each
 * finding the transactions that hold an entry it asks for, and answers each transaction with its entries in
 * order, as many as the page's limit, with how many it holds and whether more were left out, which its own
 * filter `transactionId` reads on in `listAuditEntries`, a page at a time, each as `listAuditEntries` gives it: with the same names, the same values shown or held
 * back, and the same person kept for a record merged since. Who acted, through what and from where, and
 * the first record changed, are the first entry's. An entry written before the trail kept the transaction
 * is a transaction of its own. A person's history keeps the ceiling of the records it follows.
 */
final readonly class ListAuditTransactions
{
    /**
     * @param  AuditReader  $reader  The trail.
     * @param  PersonRepository  $people  The person a merged record's id leads to, and the records merged into a person.
     * @param  Authorizer  $permissions  Which of a person's fields the caller may see.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     * @param  PersonalTokenService  $tokens  The names of the personal tokens entries were made with.
     * @param  AuditRecordNames  $names  The names of the people, keys and records entries name.
     */
    public function __construct(
        private AuditReader $reader,
        private PersonRepository $people,
        private Authorizer $permissions,
        private DayRanges $ranges,
        private PersonalTokenService $tokens,
        private AuditRecordNames $names,
    ) {}

    /**
     * One page of the transactions asked for.
     *
     * @param  ListAuditTransactionsRequest  $request  The filters and the page.
     * @return AuditTransactionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \RuntimeException When a kept-apart value does not decrypt.
     * @throws \JsonException When an entry's changes are not JSON.
     */
    public function __invoke(ListAuditTransactionsRequest $request): AuditTransactionList|Refusal
    {
        $about = $request->aboutPersonId();
        $actor = $request->actorPersonId();
        [$recordType, $recordId] = $request->record();
        $filter = $request->filter(
            $this->ranges,
            $about === null ? [] : $this->people->getMergedIds($about),
            $actor === null ? [] : $this->people->getMergedIds($actor),
            $recordId !== null && $recordType === (new Person)->getAuditRecordType() ? $this->people->getMergedIds($recordId) : [],
        );
        $read = $this->reader->readTransactions($filter, new PermittedAuditReading(Caller::of($request), $this->permissions, $this->people), $request->page());
        if (! $read instanceof AuditTransactionPage) {
            return $read;
        }

        $entries = array_merge([], ...array_map(static fn (AuditTransactionView $transaction): array => $transaction->entries, $read->transactions));
        $named = [];
        foreach ($entries as $entry) {
            array_push($named, ...array_filter([$entry->actor->personId, $entry->actor->forPersonId], static fn (?string $id): bool => $id !== null));
        }
        $keptFor = $this->people->resolveMergedIds(array_values(array_unique($named)));
        $tokenNames = $this->tokens->names(AuditEntry::personalTokenIds($entries));
        $names = $this->names->of(AuditEntry::namedIds($entries, $keptFor));

        $items = array_map(static fn (AuditTransactionView $transaction): AuditTransaction => AuditTransaction::of(
            $transaction->id,
            array_map(static fn (AuditEntryView $entry): AuditEntry => AuditEntry::of($entry, $keptFor, $tokenNames, $names), $transaction->entries),
            $transaction->entryCount,
        ), $read->transactions);

        return new AuditTransactionList($items, $read->nextCursor, $read->previousCursor, $read->totalSize, $read->totalSizeIsMore, $read->recordsNotFollowed);
    }
}
