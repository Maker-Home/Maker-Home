<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\AuditEntryType;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Resources\Reference;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\RecordNames;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * One entry of the audit trail, as the API gives it (AUD-1 to AUD-5, AUD-9). Entries are
 * only ever added (AUD-6).
 */
#[Example(['id' => 'Bs5kD8tL', 'at' => '2030-05-04T18:30:00Z', 'type' => 'change', 'operationId' => 'changePerson', 'requestId' => 'Kq7m8sHd', 'transactionId' => 'Hn6bT2sW'])]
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
     * @param  ?string  $requestId  The request it was made in (LOG-2): a request id, never a record's (`RequestIds`).
     * @param  ?string  $transactionId  The transaction it was committed in: every entry of one commit shares it, so one act that changed several records is read as one. Null for an entry stored with none.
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
        public ?string $requestId,
        public ?string $transactionId,
    ) {}

    /**
     * The answer for an entry as the reader shows it.
     *
     * @param  AuditEntryView  $entry  The entry.
     * @param  array<string, string>  $keptFor  For a person's id that names a record merged into another,
     *                                          the id of the person kept, which the answer names in its
     *                                          place; the entry as stored is never changed (MEM-14).
     * @param  array<string, string>  $tokenNames  The name of each personal token the entries were made
     *                                             with or are about, by its id ({@see personalTokenIds()}).
     * @param  RecordNames  $names  The names of the people, keys and records the entries name, and the people and
     *                              keys themselves, as they stand when the trail is read ({@see namedIds()}).
     *
     * @throws \LogicException When an id the trail keeps is not a public id, which only a broken row can be:
     *                         a database migration's record alone is named by its name ({@see AuditEntryView::recordName()}).
     */
    public static function of(AuditEntryView $entry, array $keptFor = [], array $tokenNames = [], RecordNames $names = new RecordNames): self
    {
        $actor = $entry->actor;
        $person = static fn (?string $id): ?Reference => $id === null ? null : self::mention($names, self::personType(), $keptFor[$id] ?? $id);

        return new self(
            self::id($entry->id),
            $entry->at,
            $entry->type,
            new AuditActor($actor->type, $person($actor->personId), $actor->integrationKeyId === null ? null : self::mention($names, (new IntegrationKey)->getAuditRecordType(), $actor->integrationKeyId), $person($actor->forPersonId), $actor->cause),
            new AuditCredential($actor->credentialType, self::scopesOf($actor->scope), self::personalToken($actor, $tokenNames)),
            $actor->operationId,
            new AuditRecord($entry->recordType, self::idOrNull($entry->recordPublicId()), $entry->recordName() ?? self::tokenNameOf($entry, $tokenNames) ?? $names->nameIn($entry->recordType, $entry->recordId, $entry->changes), self::parentOf($names, $entry)),
            array_map(static fn (AuditFieldChange $change): AuditChange => new AuditChange(
                $change->field,
                $change->auditClass,
                $change->shown && $change->hasBefore ? $change->before : null,
                $change->shown && $change->hasAfter ? $change->after : null,
            ), $entry->changes),
            new AuditOrigin($actor->statedAddress, $actor->connectionAddress, $actor->addressVouchedBy, self::idOrNull($actor->vouchingIntegrationKeyId)),
            $actor->requestId,
            $entry->transactionId,
        );
    }

    /**
     * The scopes a call's token carried, as the trail keeps them, separated by spaces: a value the catalogue
     * does not hold now is left out.
     *
     * @param  ?string  $kept  The scopes as kept; null where no token came.
     * @return list<TokenScope>
     */
    private static function scopesOf(?string $kept): array
    {
        if ($kept === null || $kept === '') {
            return [];
        }

        return array_values(array_filter(array_map(static fn (string $value): ?TokenScope => TokenScope::tryFrom($value), explode(' ', $kept))));
    }

    /**
     * The ids of the personal tokens a page's entries were made with or are about, each once: an entry of a
     * personal token's call names the token's own sign-in session, whose id is the token's, and an entry
     * whose record is a sign-in session may be a token's revoking or end (API-18). A browser's session is
     * among them and is given no name, since only a personal token's is read.
     *
     * @param  list<AuditEntryView>  $entries  The page's entries.
     * @return list<string>
     */
    public static function personalTokenIds(array $entries): array
    {
        $sessionType = (new SignInSession)->getAuditRecordType();
        $ids = [];
        foreach ($entries as $entry) {
            if ($entry->actor->credentialType === CredentialType::PersonalToken && $entry->actor->signInSessionId !== null) {
                $ids[$entry->actor->signInSessionId] = true;
            }
            if ($entry->recordType === $sessionType) {
                $ids[$entry->recordId] = true;
            }
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * The ids a page's entries name a person, a key or a record by, each once, by the type of record, for their
     * names to be read for the page at once: each person who acted or was acted for, as the person kept where
     * their record was merged into another; each key that acted; and each record with a public id.
     *
     * @param  list<AuditEntryView>  $entries  The page's entries.
     * @param  array<string, string>  $keptFor  For a person's id that names a record merged into another, the id of the person kept.
     * @return array<string, list<string>>
     */
    public static function namedIds(array $entries, array $keptFor): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            foreach ([$entry->actor->personId, $entry->actor->forPersonId] as $personId) {
                if ($personId !== null) {
                    $ids[self::personType()][$keptFor[$personId] ?? $personId] = true;
                }
            }
            if ($entry->actor->integrationKeyId !== null) {
                $ids[(new IntegrationKey)->getAuditRecordType()][$entry->actor->integrationKeyId] = true;
            }
            $recordId = $entry->recordPublicId();
            if ($recordId !== null) {
                $ids[$entry->recordType][$recordId] = true;
            }
        }

        return array_map(static fn (array $byId): array => array_map('strval', array_keys($byId)), $ids);
    }

    /**
     * The reference to a person or a key an entry names: by its record where it is on file, so a person is
     * mentioned as a person is; otherwise by its id, with the id's text as its name.
     *
     * @param  RecordNames  $names  The records read for the page.
     * @param  string  $recordType  The type, as the trail names it.
     * @param  string  $id  The public id.
     *
     * @throws \LogicException When the id is not a public id.
     */
    private static function mention(RecordNames $names, string $recordType, string $id): Reference
    {
        $record = $names->record($recordType, $id);

        return $record === null ? Reference::byId(self::id($id), $id) : Reference::of($record);
    }

    /**
     * The record an entry's record belongs to, where its type is named through it and it is on file.
     *
     * @param  RecordNames  $names  The records read for the page.
     * @param  AuditEntryView  $entry  The entry.
     *
     * @throws \LogicException When the parent's id is not a public id.
     */
    private static function parentOf(RecordNames $names, AuditEntryView $entry): ?AuditRecordParent
    {
        $parent = $names->parent($entry->recordType, $entry->recordId);

        return $parent === null ? null : new AuditRecordParent($parent->type, self::id($parent->id), $parent->name);
    }

    /**
     * The type of record a person is, as the trail names it.
     */
    private static function personType(): string
    {
        return (new Person)->getAuditRecordType();
    }

    /**
     * The name of the personal token an entry's record is, or null for any other record: a browser's
     * session is never named, since its device is sensitive (API-18).
     *
     * @param  AuditEntryView  $entry  The entry.
     * @param  array<string, string>  $tokenNames  The tokens' names by their ids.
     */
    private static function tokenNameOf(AuditEntryView $entry, array $tokenNames): ?string
    {
        return $entry->recordType === (new SignInSession)->getAuditRecordType() ? ($tokenNames[$entry->recordId] ?? null) : null;
    }

    /**
     * The personal token an entry was made with, or null for any other credential.
     *
     * @param  Actor  $actor  Who acted, and through what.
     * @param  array<string, string>  $tokenNames  The tokens' names by their ids.
     *
     * @throws \LogicException When the token's id is not a public id.
     */
    private static function personalToken(Actor $actor, array $tokenNames): ?Reference
    {
        $id = $actor->credentialType === CredentialType::PersonalToken ? $actor->signInSessionId : null;
        $name = $id === null ? null : ($tokenNames[$id] ?? null);

        return $id === null || $name === null ? null : Reference::byId(self::id($id), $name);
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
