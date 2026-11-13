<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\HookAnnouncer;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Database\RuntimeEnvironment;
use App\Support\IntegrationKeys\KeyText;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * The integration keys (docs/design.md API-22, API-17, PRM-12, SEC-29): the one place they are made,
 * changed, replaced, revoked, found and listed, and where a presented key is checked.
 *
 * A key's text is made from the system's random source and shown once; the record keeps the short id
 * and the secret's hash, and a presented key is found by its short id and compared by the hash, in
 * constant time. Replacing a key gives it a new secret in one step, so the old text stops working at
 * once. Revoking it ends it now; a revoked key, like one past its end, is refused at its next call.
 * Making a key announces `integrationKey.created`, revoking it `integrationKey.revoked`, each in the
 * transaction of the change. What a maker may give a key is {@see KeyGrantRules}' answer, asked before
 * these write.
 *
 * A development environment or a browser stage makes its frontend's key with a text it already names
 * ({@see makeKnown()}); that is refused in production, where a key's text comes only from the random
 * source.
 */
final readonly class IntegrationKeyService
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /**
     * @param  ConnectionInterface  $database  The transaction of each change.
     * @param  RandomSource  $random  Makes each short id and secret.
     * @param  HookAnnouncer  $hooks  Announces a key made or revoked.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the list.
     * @param  KeyHealth  $health  Filters the list by quiet.
     * @param  RuntimeEnvironment  $environment  Where this runs, for the one key production refuses.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RandomSource $random,
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
        private CursorPager $pager,
        private KeyHealth $health,
        private RuntimeEnvironment $environment,
    ) {}

    /**
     * Make a key. Its permissions have passed {@see KeyGrantRules}; the caller has its actor set.
     *
     * @param  string  $name  What it is called.
     * @param  IntegrationKeyKind  $kind  What it is for, as the rules found.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  ?\DateTimeImmutable  $endsAt  When it stops working; null for no end.
     * @param  ?int  $expectedEverySeconds  How often it is expected to call at least; null for no expectation.
     * @param  PublicId  $madeBy  The person making it.
     */
    public function make(string $name, IntegrationKeyKind $kind, array $permissions, ?\DateTimeImmutable $endsAt, ?int $expectedEverySeconds, PublicId $madeBy): MadeKey
    {
        $text = new KeyText($this->randomText(KeyText::SHORT_ID_LENGTH), $this->randomText(KeyText::SECRET_LENGTH));

        return $this->saveNew($text, $name, $kind, $permissions, $endsAt, $expectedEverySeconds, $madeBy);
    }

    /**
     * Make a key whose text is given, as a development environment and a browser stage make the key of
     * the frontend they start with that text already in its environment. Its permissions have passed
     * {@see KeyGrantRules}; the caller has its actor set.
     *
     * @param  KeyText  $text  The key's text.
     * @param  string  $name  What it is called.
     * @param  IntegrationKeyKind  $kind  What it is for, as the rules found.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  PublicId  $madeBy  The person making it.
     *
     * @throws \LogicException In production, where every key's text comes from the random source.
     */
    public function makeKnown(KeyText $text, string $name, IntegrationKeyKind $kind, array $permissions, PublicId $madeBy): MadeKey
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('A key with a given text is made only in development and in a test run.');
        }

        return $this->saveNew($text, $name, $kind, $permissions, null, null, $madeBy);
    }

    /**
     * Save a new key with its text and announce it, in one transaction.
     *
     * @param  KeyText  $text  The key's text.
     * @param  string  $name  What it is called.
     * @param  IntegrationKeyKind  $kind  What it is for.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  ?\DateTimeImmutable  $endsAt  When it stops working; null for no end.
     * @param  ?int  $expectedEverySeconds  How often it is expected to call at least; null for no expectation.
     * @param  PublicId  $madeBy  The person making it.
     */
    private function saveNew(KeyText $text, string $name, IntegrationKeyKind $kind, array $permissions, ?\DateTimeImmutable $endsAt, ?int $expectedEverySeconds, PublicId $madeBy): MadeKey
    {
        return $this->database->transaction(function () use ($text, $name, $kind, $permissions, $endsAt, $expectedEverySeconds, $madeBy): MadeKey {
            $key = new IntegrationKey([
                'short_code' => $text->shortId,
                'name' => $name,
                'kind' => $kind,
                'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
                'secret_hash' => $text->secretHash(),
                'ends_at' => $endsAt,
                'expected_every_seconds' => $expectedEverySeconds,
                'made_by_person' => $madeBy->value,
                'revoked_at' => null,
            ]);
            $key->save();
            $this->hooks->announce(HookName::IntegrationKeyCreated, [
                'integrationKeyId' => $key->public_id,
                'kind' => $kind->value,
                'readsPersonalData' => array_filter($permissions, static fn (Permission $permission): bool => $permission->readsPersonalData()) !== [],
                'madeByPersonId' => $madeBy->value,
            ]);

            return new MadeKey($key, $text);
        });
    }

    /**
     * Change what was sent of a key. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  A key that is not revoked.
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changeExpectation  Whether the expectation was sent.
     * @param  ?int  $expectedEverySeconds  The new expectation, when sent; null for none.
     */
    public function change(IntegrationKey $key, ?string $name, bool $changeExpectation, ?int $expectedEverySeconds): IntegrationKey
    {
        if ($name !== null) {
            $key->name = $name;
        }
        if ($changeExpectation) {
            $key->expected_every_seconds = $expectedEverySeconds;
        }
        if ($key->isDirty()) {
            $this->database->transaction(static fn (): bool => $key->save());
        }

        return $key;
    }

    /**
     * Give a key a new secret: its old text stops working at once. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  A key that is not revoked.
     */
    public function replace(IntegrationKey $key): MadeKey
    {
        $text = new KeyText($key->short_code, $this->randomText(KeyText::SECRET_LENGTH));
        $key->secret_hash = $text->secretHash();
        $this->database->transaction(static fn (): bool => $key->save());

        return new MadeKey($key, $text);
    }

    /**
     * Revoke a key now: it is refused from its next call. A key already revoked is left as it is and not
     * announced again. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key.
     */
    public function revoke(IntegrationKey $key): void
    {
        if ($key->revoked_at !== null) {
            return;
        }
        $this->database->transaction(function () use ($key): void {
            $key->revoked_at = $this->now();
            $key->save();
            $this->hooks->announce(HookName::IntegrationKeyRevoked, ['integrationKeyId' => $key->public_id]);
        });
    }

    /**
     * A key by its public id, revoked or not.
     *
     * @param  string  $publicId  The id as a path gave it.
     */
    public function find(string $publicId): ?IntegrationKey
    {
        return IntegrationKey::query()->where('public_id', $publicId)->first();
    }

    /**
     * A key by its row key, revoked or not.
     *
     * @param  int  $rowId  The row key.
     */
    public function byRowId(int $rowId): ?IntegrationKey
    {
        return IntegrationKey::query()->whereKey($rowId)->first();
    }

    /**
     * The live key a presented text is: found by its short id, its secret compared with the hash in
     * constant time, not revoked and not past its end.
     *
     * While the table's migration is pending no key is live, so the server still answers.
     *
     * @param  string  $presented  The text as sent.
     */
    public function liveKeyOf(#[\SensitiveParameter] string $presented): ?IntegrationKey
    {
        $text = KeyText::parse($presented);
        if ($text === null) {
            return null;
        }
        try {
            $key = IntegrationKey::query()->where('short_code', $text->shortId)->first();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return null;
            }

            throw $exception;
        }
        if ($key === null || ! $text->matches($key->secret_hash) || ! $key->isLiveAt($this->now())) {
            return null;
        }

        return $key;
    }

    /**
     * What a key holds now: what it was given while it is live, and nothing once it is revoked or past
     * its end.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    public function heldBy(PublicId $integrationKeyId): array
    {
        try {
            $key = $this->find($integrationKeyId->value);
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return [];
            }

            throw $exception;
        }

        return $key !== null && $key->isLiveAt($this->now()) ? $key->givenPermissions() : [];
    }

    /**
     * One page of the keys, the newest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?bool  $quiet  Only keys that have, or have not, gone quiet; null for both.
     * @param  ?bool  $revoked  Only keys that are, or are not, revoked; null for both.
     * @return Page<IntegrationKey>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?bool $quiet, ?bool $revoked): Page|Refusal
    {
        $query = IntegrationKey::query();
        if ($revoked !== null) {
            $revoked ? $query->whereNotNull('revoked_at') : $query->whereNull('revoked_at');
        }
        if ($quiet !== null) {
            $query = $this->health->whereQuiet($query, $quiet);
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderByDesc('id');

        /** @var Page<IntegrationKey>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * The keys that are expected to call and are not revoked, in the order they were made.
     *
     * @return list<IntegrationKey>
     */
    public function expected(): array
    {
        return array_values(IntegrationKey::query()->whereNotNull('expected_every_seconds')->whereNull('revoked_at')->orderBy('id')->get()->all());
    }

    /**
     * Random base62 text from the system's random source.
     *
     * @param  int  $length  How many characters.
     */
    private function randomText(int $length): string
    {
        $alphabet = KeyText::alphabet();
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= $alphabet[$this->random->integer(0, strlen($alphabet) - 1)];
        }

        return $text;
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
