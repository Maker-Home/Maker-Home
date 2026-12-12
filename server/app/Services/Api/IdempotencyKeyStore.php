<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\PersonAuthorizationType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\AuthorizedPerson;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\StoredResponse;
use App\Support\PublicId;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The working store of `idempotency_keys` (docs/design.md API-4, D154): the first answer to each
 * caller's `Idempotency-Key` on each operation, kept so a repeat is answered with it.
 *
 * A row is working state, not a record: it is written here, through the working store, and nowhere else. An answer's body can carry
 * a secret shown once, so it is kept encrypted under its own derived key. A key is answered from its row
 * for `idempotencyKeyHours`; after that the key is free, its next use writes its row again, and the
 * daily purge removes the row ({@see purge()}). A row also names the people whose records the answer held,
 * with the visibility classes of each that it showed, so a repeat is answered from it only while the
 * caller may still see as much (R129); a row kept before that was recorded names nobody. It names too
 * the people the answer named by a rule of their part, the roster's among them, each with the rule and
 * the record it asks about, so a repeat is answered from it only while that rule still gives them; while
 * the migration that adds that column is pending, a row is kept and answered as it was before.
 */
final readonly class IdempotencyKeyStore
{
    /** The setting: how many hours a key's first answer is kept for. */
    public const string HOURS_SETTING = 'idempotencyKeyHours';

    /** Its default. */
    public const int DEFAULT_HOURS = 24;

    /** The derived key that encrypts kept answers. */
    public const string PURPOSE_NAME = 'idempotentAnswer';

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  Encrypts the kept answers.
     * @param  ClockInterface  $clock  The time.
     * @param  SettingsReader  $settings  The settings.
     * @param  ResponseAuthorizationsColumn  $reaches  Whether the row keeps the people named by a rule yet.
     */
    public function __construct(
        private WorkingStore $working,
        private Keyring $keyring,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private ResponseAuthorizationsColumn $reaches,
    ) {}

    /**
     * The first answer to a claimed key, while it is kept.
     *
     * @param  IdempotencyClaim  $claim  The caller, operation and key.
     * @return ?StoredResponse Null when the key has no live answer, or one whose people named by a rule cannot be read.
     */
    public function find(IdempotencyClaim $claim): ?StoredResponse
    {
        $row = $this->working->table(WorkingTable::IdempotencyKeys)
            ->where('caller', $claim->caller)
            ->where('operation_id', $claim->operationId)
            ->where('key', $claim->key)
            ->where('created_at', '>', $this->oldestKept()->format('Y-m-d H:i:s.uP'))
            ->first(['request_fingerprint', 'status', 'content_type', 'body', 'response_people', ...($this->reaches->isThere() ? ['response_authorizations'] : [])]);
        $reached = $row === null ? null : self::reached(($row->response_authorizations ?? null) === null ? null : (string) $row->response_authorizations);
        if ($row === null || $reached === null) {
            return null;
        }

        return new StoredResponse(
            (string) $row->request_fingerprint,
            (int) $row->status,
            $row->content_type === null ? null : (string) $row->content_type,
            $this->keyring->decrypt(self::purpose(), (string) $row->body),
            self::people($row->response_people === null ? null : (string) $row->response_people),
            $reached,
        );
    }

    /**
     * The people a kept answer held, as its row writes them.
     *
     * @param  ?string  $written  The column's text, a JSON object of lists of class values, or null for a row kept before it was recorded.
     * @return array<string, list<string>>
     */
    private static function people(?string $written): array
    {
        $decoded = $written === null ? [] : json_decode($written, true, 4, JSON_THROW_ON_ERROR);
        $people = [];
        foreach (is_array($decoded) ? $decoded : [] as $personId => $classes) {
            $people[(string) $personId] = array_values(array_filter(is_array($classes) ? $classes : [], 'is_string'));
        }

        return $people;
    }

    /**
     * The people a kept answer named by a rule of their part, as its row writes them; null where an entry
     * names a rule there is not, or is not whole, so the repeat is answered afresh and never from a row
     * whose people cannot be asked about.
     *
     * @param  ?string  $written  The column's text, a JSON list of objects, or null for a row kept before it was recorded.
     * @return ?list<AuthorizedPerson>
     */
    private static function reached(?string $written): ?array
    {
        $decoded = $written === null ? [] : json_decode($written, true, 4, JSON_THROW_ON_ERROR);
        $reached = [];
        foreach (is_array($decoded) ? $decoded : [] as $entry) {
            $personId = is_array($entry) && is_string($entry['personId'] ?? null) ? PublicId::fromText($entry['personId']) : null;
            $type = is_array($entry) && is_string($entry['type'] ?? null) ? PersonAuthorizationType::tryFrom($entry['type']) : null;
            $reference = is_array($entry) && is_string($entry['reference'] ?? null) ? $entry['reference'] : null;
            if (! $personId instanceof PublicId || $type === null || $reference === null) {
                return null;
            }
            $reached[] = new AuthorizedPerson($personId, $type, $reference);
        }

        return $reached;
    }

    /**
     * Keep the first answer to a claimed key, inside the operation's own transaction, so that the answer
     * is kept exactly when the operation's change is.
     *
     * @param  IdempotencyClaim  $claim  The caller, operation, key and request.
     * @param  Response  $response  The answer.
     * @param  array<string, list<VisibilityClass>>  $people  The people whose records it held, by their public
     *                                                        id, with the classes of their fields it showed.
     * @param  list<AuthorizedPerson>  $reached  The people it named whom a rule of their part gave the caller.
     *
     * @throws \LogicException When the answer's body cannot be read, as a streamed file's cannot: an empty
     *                         answer is never kept to answer a repeat (API-4).
     */
    public function keep(IdempotencyClaim $claim, Response $response, array $people = [], array $reached = []): void
    {
        $content = $response->getContent();
        if ($content === false) {
            throw new \LogicException('An answer whose body cannot be read, such as a streamed file, is never kept under an idempotency key.');
        }
        $contentType = $response->headers->get('Content-Type');
        // While the column's migration is pending, the row is kept as it was before.
        $reachesKept = $this->reaches->isThere();
        $row = [
            'caller' => $claim->caller,
            'operation_id' => $claim->operationId,
            'key' => $claim->key,
            'request_fingerprint' => $claim->requestFingerprint,
            'status' => $response->getStatusCode(),
            'content_type' => $contentType,
            'body' => $this->keyring->encrypt(self::purpose(), $content),
            'response_people' => json_encode((object) array_map(static fn (array $classes): array => array_map(static fn (VisibilityClass $class): string => $class->value, $classes), $people), JSON_THROW_ON_ERROR),
            ...($reachesKept ? ['response_authorizations' => json_encode(array_map(static fn (AuthorizedPerson $person): array => ['personId' => $person->personId->value, 'type' => $person->type->value, 'reference' => $person->reference], $reached), JSON_THROW_ON_ERROR)] : []),
            'created_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
        ];
        $this->working->write(WorkingTable::IdempotencyKeys, static fn (Builder $table): int => $table->upsert(
            [$row],
            ['caller', 'operation_id', 'key'],
            ['request_fingerprint', 'status', 'content_type', 'body', 'response_people', ...($reachesKept ? ['response_authorizations'] : []), 'created_at'],
        ));
    }

    /**
     * Remove the kept answers no repeat is answered from any more: those kept `idempotencyKeyHours` ago or
     * longer. A kept answer can carry a secret shown once, so it is kept no longer than it serves (SEC-64).
     *
     * @return int How many went.
     */
    public function purge(): int
    {
        $oldest = $this->oldestKept()->format('Y-m-d H:i:s.uP');

        return $this->working->write(WorkingTable::IdempotencyKeys, static fn (Builder $table): int => $table->where('created_at', '<=', $oldest)->delete());
    }

    /**
     * The oldest moment a kept answer still counts from.
     */
    private function oldestKept(): \DateTimeImmutable
    {
        $hours = max(1, $this->settings->integer(self::HOURS_SETTING));

        return $this->clock->now()->sub(new \DateInterval('PT'.$hours.'H'));
    }

    /**
     * The key purpose of kept answers.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }
}
