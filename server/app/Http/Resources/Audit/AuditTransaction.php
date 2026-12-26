<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\Contract\Example;

/**
 * One transaction of the audit trail, as the API gives it (AUD-1, AUD-7): every entry one
 * commit wrote, so one act that changed several records is read as one. Who acted, through what and from
 * where are its first entry's, which every entry of one commit shares.
 */
#[Example(['id' => 'Hn6bT2sW', 'at' => '2030-05-04T18:30:00Z', 'operationId' => 'changePerson', 'requestId' => 'Kq7m8sHd', 'entryCount' => 2, 'entriesTruncated' => false])]
final readonly class AuditTransaction
{
    /**
     * @param  string  $id  The transaction's id, which its entries carry as `transactionId`; for an entry stored with none, the entry's own id, so such an entry is a transaction of its own.
     * @param  \DateTimeInterface  $at  When its first entry answered was made.
     * @param  AuditActor  $actor  Who did it.
     * @param  AuditCredential  $credential  Through which credential, and with what scope.
     * @param  ?string  $operationId  The operation used.
     * @param  AuditOrigin  $from  Where the request came from (SEC-54).
     * @param  ?string  $requestId  The request it was made in (LOG-2).
     * @param  AuditRecord  $record  The record it is read by: the first of its entries' records that belongs to no other record of it, else the first entry's, with the record it belongs to, as an entry names it.
     * @param  list<AuditEntry>  $entries  Its entries, each whole: those the list's filters matched first, then the rest, each part oldest first; at most as many as the list's page limit.
     * @param  int  $entryCount  How many entries it holds in all.
     * @param  bool  $entriesTruncated  Whether it holds more entries than `entries` gives: the rest are read by `listAuditEntries` under the filter `transactionId` with its id.
     */
    public function __construct(
        public string $id,
        public \DateTimeInterface $at,
        public AuditActor $actor,
        public AuditCredential $credential,
        public ?string $operationId,
        public AuditOrigin $from,
        public ?string $requestId,
        public AuditRecord $record,
        public array $entries,
        public int $entryCount,
        public bool $entriesTruncated,
    ) {}

    /**
     * The answer for a transaction from the answers for its entries.
     *
     * @param  string  $id  The transaction's id.
     * @param  non-empty-list<AuditEntry>  $entries  Its first entries, oldest first.
     * @param  int  $entryCount  How many entries it holds in all.
     */
    public static function of(string $id, array $entries, int $entryCount): self
    {
        $first = $entries[0];
        $at = $first->at;
        foreach ($entries as $entry) {
            $at = $entry->at < $at ? $entry->at : $at;
        }

        return new self($id, $at, $first->actor, $first->credential, $first->operationId, $first->from, $first->requestId, self::headline($entries), $entries, $entryCount, $entryCount > count($entries));
    }

    /**
     * The record a transaction is read by: the first of its entries whose record does not belong to another
     * record of the same transaction, so a parent updated after its child is written is still the one named;
     * where every record belongs to another of them, the first entry's.
     *
     * @param  non-empty-list<AuditEntry>  $entries  Its entries.
     */
    private static function headline(array $entries): AuditRecord
    {
        $inRow = [];
        foreach ($entries as $entry) {
            if ($entry->record->id !== null) {
                $inRow[$entry->record->type."\0".$entry->record->id->value] = true;
            }
        }
        foreach ($entries as $entry) {
            $parent = $entry->record->parent;
            if ($parent === null || ! isset($inRow[$parent->type."\0".$parent->id->value])) {
                return $entry->record;
            }
        }

        return $entries[0]->record;
    }
}
