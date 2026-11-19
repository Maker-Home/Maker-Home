<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\AuditEntryType;
use App\Enums\Catalogue\TokenScope;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * One entry of the audit trail, as the API gives it (docs/design.md AUD-1 to AUD-5, AUD-9). Entries are
 * only ever added (AUD-6).
 */
final readonly class AuditEntry
{
    /**
     * @param  PublicId  $id  The entry's id.
     * @param  \DateTimeInterface  $at  When the change was made.
     * @param  AuditEntryType  $type  What the entry is about.
     * @param  AuditActor  $actor  Who did it.
     * @param  AuditCredential  $credential  Through which credential, and with what scope.
     * @param  ?string  $operationId  The operation used.
     * @param  AuditRecord  $record  The record.
     * @param  list<AuditChange>  $changes  Each field's change.
     * @param  AuditOrigin  $from  Where the request came from (SEC-54).
     * @param  ?PublicId  $requestId  The request it was made in (LOG-2).
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $at,
        public AuditEntryType $type,
        public AuditActor $actor,
        public AuditCredential $credential,
        public ?string $operationId,
        public AuditRecord $record,
        public array $changes,
        public AuditOrigin $from,
        public ?PublicId $requestId,
    ) {}

    /**
     * The answer for an entry as the reader shows it.
     *
     * @param  AuditEntryView  $entry  The entry.
     * @param  array<string, string>  $keptFor  For a person's id that names a record merged into another,
     *                                          the id of the person kept, which the answer names in its
     *                                          place; the entry as stored is never changed (R73).
     *
     * @throws \LogicException When an id the trail keeps is not a public id, which only a broken row can be:
     *                         a database migration's record alone is named by its name ({@see AuditEntryView::recordName()}).
     */
    public static function of(AuditEntryView $entry, array $keptFor = []): self
    {
        $actor = $entry->actor;
        $person = static fn (?string $id): ?PublicId => self::idOrNull($id === null ? null : ($keptFor[$id] ?? $id));

        return new self(
            self::id($entry->id),
            $entry->at,
            $entry->type,
            new AuditActor($actor->type, $person($actor->personId), self::idOrNull($actor->integrationKeyId), $person($actor->forPersonId), $actor->cause),
            new AuditCredential($actor->credentialType, $actor->scope === null ? null : TokenScope::tryFrom($actor->scope)),
            $actor->operationId,
            new AuditRecord($entry->recordType, self::idOrNull($entry->recordPublicId()), $entry->recordName()),
            array_map(static fn (AuditFieldChange $change): AuditChange => new AuditChange(
                $change->field,
                $change->auditClass,
                $change->shown && $change->hasBefore ? $change->before : null,
                $change->shown && $change->hasAfter ? $change->after : null,
            ), $entry->changes),
            new AuditOrigin($actor->statedAddress, $actor->connectionAddress, $actor->addressVouchedBy, self::idOrNull($actor->vouchingIntegrationKeyId)),
            self::idOrNull($actor->requestId),
        );
    }

    /**
     * A public id the trail keeps.
     *
     * @param  string  $text  The id.
     *
     * @throws \LogicException When it is not one.
     */
    private static function id(string $text): PublicId
    {
        $id = PublicId::fromText($text);
        if ($id instanceof Refusal) {
            throw new \LogicException('The audit trail names every record and entry by its public id.');
        }

        return $id;
    }

    /**
     * A public id the trail may keep, or null.
     *
     * @param  ?string  $text  The id, or nothing.
     *
     * @throws \LogicException When it is given and is not one.
     */
    private static function idOrNull(?string $text): ?PublicId
    {
        return $text === null ? null : self::id($text);
    }
}
