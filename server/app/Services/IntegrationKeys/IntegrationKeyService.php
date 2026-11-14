<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\HookAnnouncer;
use App\Contracts\IntegrationKeys\KeySecretCheck;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Permissions\RoleHoldings;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Database\RuntimeEnvironment;
use App\Support\IntegrationKeys\KeyStanding;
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
 * constant time, with the same work done for a short id that names no key. Replacing a key gives it a
 * new secret in one step, so the old text stops working at once, and makes the replacer its maker.
 * Revoking it ends it now; a revoked key, like one past its end, is refused at its next call. Making a
 * key announces `integrationKey.created`, replacing it `integrationKey.replaced` and revoking it
 * `integrationKey.revoked`, each in the transaction of the change and each naming the key's maker.
 * Revoking, replacing and changing read the key again under a lock inside their transaction and decide
 * from that copy, so two at once never both act on a key. What a maker may give a key is
 * {@see KeyGrantRules}' answer, asked before these write.
 *
 * A key's kind follows from its permissions ({@see IntegrationKeyKind::of()}) and is never stored. What a
 * key holds is derived at each call (R71): a key of fixed shape, the frontend's, holds its shape while it
 * is live; a general key holds what it was given that its maker's roles still give for every record, and
 * nothing while its maker is suspended or no longer stands. A key of any kind has outlived its maker when
 * the maker is gone, suspended, or no longer holds by their roles everything the key was given: it is
 * listed for a system admin to look at (PRM-8), and a frontend's key goes on working meanwhile.
 *
 * A development environment or a browser stage makes its frontend's key with a text it already names
 * ({@see makeKnown()}); that is refused in production, where a key's text comes only from the random
 * source.
 */
final readonly class IntegrationKeyService
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** What a presented secret is compared with when its short id names no key, so both paths do the same work. */
    private const string NO_KEY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * @param  ConnectionInterface  $database  The transaction of each change.
     * @param  RandomSource  $random  Makes each short id and secret.
     * @param  HookAnnouncer  $hooks  Announces a key made or revoked.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the list.
     * @param  KeyHealth  $health  Filters the list by quiet.
     * @param  PersonRecords  $people  Finds a key's maker.
     * @param  RoleHoldings  $holdings  What the maker's roles give now.
     * @param  Suspensions  $suspensions  Whether the maker is suspended now.
     * @param  RuntimeEnvironment  $environment  Where this runs, for the one key production refuses.
     * @param  KeySecretCheck  $secrets  Compares a presented secret with a hash.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RandomSource $random,
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
        private CursorPager $pager,
        private KeyHealth $health,
        private PersonRecords $people,
        private RoleHoldings $holdings,
        private Suspensions $suspensions,
        private RuntimeEnvironment $environment,
        private KeySecretCheck $secrets,
    ) {}

    /**
     * Make a key. Its permissions have passed {@see KeyGrantRules}; the caller has its actor set.
     *
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  ?\DateTimeImmutable  $endsAt  When it stops working; null for no end.
     * @param  ?int  $expectedEverySeconds  How often it is expected to call at least; null for no expectation.
     * @param  PublicId  $madeBy  The person making it.
     *
     * @throws \InvalidArgumentException When the permissions fit no kind: the frontend's one permission
     *                                   beside another.
     */
    public function make(string $name, array $permissions, ?\DateTimeImmutable $endsAt, ?int $expectedEverySeconds, PublicId $madeBy): MadeKey
    {
        $text = new KeyText($this->randomText(KeyText::SHORT_ID_LENGTH), $this->randomText(KeyText::SECRET_LENGTH));

        return $this->saveNew($text, $name, $permissions, $endsAt, $expectedEverySeconds, $madeBy);
    }

    /**
     * Make a key whose text is given, as a development environment and a browser stage make the key of
     * the frontend they start with that text already in its environment. Its permissions have passed
     * {@see KeyGrantRules}; the caller has its actor set.
     *
     * @param  KeyText  $text  The key's text.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  PublicId  $madeBy  The person making it.
     *
     * @throws \LogicException In production, where every key's text comes from the random source.
     * @throws \InvalidArgumentException When the permissions fit no kind.
     */
    public function makeKnown(KeyText $text, string $name, array $permissions, PublicId $madeBy): MadeKey
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('A key with a given text is made only in development and in a test run.');
        }

        return $this->saveNew($text, $name, $permissions, null, null, $madeBy);
    }

    /**
     * Save a new key with its text and announce it, in one transaction.
     *
     * @param  KeyText  $text  The key's text.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  ?\DateTimeImmutable  $endsAt  When it stops working; null for no end.
     * @param  ?int  $expectedEverySeconds  How often it is expected to call at least; null for no expectation.
     * @param  PublicId  $madeBy  The person making it.
     *
     * @throws \InvalidArgumentException When the permissions fit no kind: the frontend's one permission
     *                                   beside another.
     */
    private function saveNew(KeyText $text, string $name, array $permissions, ?\DateTimeImmutable $endsAt, ?int $expectedEverySeconds, PublicId $madeBy): MadeKey
    {
        $kind = IntegrationKeyKind::of($permissions);
        if ($kind === null) {
            throw new \InvalidArgumentException('A frontend\'s key holds system.callerAddress.state and nothing else (API-17).');
        }

        return $this->database->transaction(function () use ($text, $name, $kind, $permissions, $endsAt, $expectedEverySeconds, $madeBy): MadeKey {
            $key = new IntegrationKey([
                'short_code' => $text->shortId,
                'name' => $name,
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
                'readsPersonalData' => self::readsPersonalData($permissions),
                'madeByPersonId' => $madeBy->value,
            ]);

            return new MadeKey($key, $text);
        });
    }

    /**
     * Change what was sent of a key. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changeExpectation  Whether the expectation was sent.
     * @param  ?int  $expectedEverySeconds  The new expectation, when sent; null for none.
     * @return IntegrationKey|Refusal The key as changed, or a refusal with code `notFound` for a key that
     *                                is revoked, by the time it is locked: a revoked key is history.
     */
    public function change(IntegrationKey $key, ?string $name, bool $changeExpectation, ?int $expectedEverySeconds): IntegrationKey|Refusal
    {
        return $this->database->transaction(function () use ($key, $name, $changeExpectation, $expectedEverySeconds): IntegrationKey|Refusal {
            $locked = $this->locked($key);
            if ($locked === null || $locked->revoked_at !== null) {
                return StandardRefusals::notFound();
            }
            if ($name !== null) {
                $locked->name = $name;
            }
            if ($changeExpectation) {
                $locked->expected_every_seconds = $expectedEverySeconds;
            }
            if ($locked->isDirty()) {
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * Give a key a new secret: its old text stops working at once, and the replacer becomes its maker
     * (R71). What the replacer may hold has passed {@see KeyGrantRules}; the caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @param  PublicId  $replacedBy  The person replacing it.
     * @return MadeKey|Refusal The key with its new text, or a refusal with code `notFound` for a key
     *                         that is revoked, by the time it is locked.
     */
    public function replace(IntegrationKey $key, PublicId $replacedBy): MadeKey|Refusal
    {
        return $this->database->transaction(function () use ($key, $replacedBy): MadeKey|Refusal {
            $locked = $this->locked($key);
            if ($locked === null || $locked->revoked_at !== null) {
                return StandardRefusals::notFound();
            }
            $text = new KeyText($locked->short_code, $this->randomText(KeyText::SECRET_LENGTH));
            $locked->secret_hash = $text->secretHash();
            $locked->made_by_person = $replacedBy->value;
            $locked->save();
            $this->hooks->announce(HookName::IntegrationKeyReplaced, [
                'integrationKeyId' => $locked->public_id,
                'readsPersonalData' => self::readsPersonalData($locked->givenPermissions()),
                'madeByPersonId' => $replacedBy->value,
            ]);

            return new MadeKey($locked, $text);
        });
    }

    /**
     * Revoke a key now: it is refused from its next call. A key already revoked, by the time it is
     * locked, is left as it is and not announced again. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     */
    public function revoke(IntegrationKey $key): void
    {
        $this->database->transaction(function () use ($key): void {
            $locked = $this->locked($key);
            if ($locked === null || $locked->revoked_at !== null) {
                return;
            }
            $locked->revoked_at = $this->now();
            $locked->save();
            $this->hooks->announce(HookName::IntegrationKeyRevoked, ['integrationKeyId' => $locked->public_id, 'madeByPersonId' => $locked->made_by_person]);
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
        $matches = $this->secrets->matches($text, $key === null ? self::NO_KEY_HASH : $key->secret_hash);
        if ($key === null || ! $matches || ! $key->isLiveAt($this->now())) {
            return null;
        }

        return $key;
    }

    /**
     * What a key holds now (R71): nothing once it is revoked or past its end; while it is live, a key of
     * fixed shape holds its shape, and a general key what it was given that its maker's roles still give
     * for every record, and nothing while its maker is suspended or no longer stands.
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

        return $key !== null && $key->isLiveAt($this->now()) ? $this->stillHeld($key) : [];
    }

    /**
     * Where a key stands now: whether it is accepted, what it holds ({@see heldBy()}), and whether it has
     * outlived its maker ({@see outlivesMaker()}).
     *
     * @param  IntegrationKey  $key  The key, revoked or not.
     */
    public function standingOf(IntegrationKey $key): KeyStanding
    {
        $now = $this->now();
        $state = match (true) {
            $key->revoked_at !== null => IntegrationKeyState::Revoked,
            ! $key->isLiveAt($now) => IntegrationKeyState::Ended,
            default => IntegrationKeyState::Working,
        };

        return new KeyStanding($state, $state === IntegrationKeyState::Working ? $this->stillHeld($key) : [], $this->outlivesMaker($key));
    }

    /**
     * Whether a key has outlived its maker (PRM-8, R71): its maker is gone, suspended, or no longer holds
     * by their roles every permission it was given. Asked of every kind of key: a frontend's key goes on
     * holding its shape, and is still listed for a system admin to replace. A maker merged into another
     * record is the person kept (MEM-14, R73).
     *
     * @param  IntegrationKey  $key  The key, revoked or not.
     */
    public function outlivesMaker(IntegrationKey $key): bool
    {
        $maker = $this->maker($key);
        if ($maker === null || $this->suspensions->isSuspended($maker)) {
            return true;
        }
        $holdings = $this->holdings->of($maker->id);
        foreach ($key->givenPermissions() as $permission) {
            if (! $holdings->gives($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The live keys that have outlived their maker, of every kind, in the order they were made: what an
     * admin reviews when a volunteer steps down (PRM-8).
     *
     * @return list<IntegrationKey>
     */
    public function outlivingTheirMaker(): array
    {
        $now = $this->now();
        $keys = IntegrationKey::query()->whereNull('revoked_at')->orderBy('id')->get()->all();

        return array_values(array_filter($keys, fn (IntegrationKey $key): bool => $key->isLiveAt($now) && $this->outlivesMaker($key)));
    }

    /**
     * One page of the keys, the newest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?bool  $quiet  Only keys that have, or have not, gone quiet; null for both.
     * @param  ?bool  $revoked  Only keys that are, or are not, revoked; null for both.
     * @param  ?bool  $readsPersonalData  Only keys one of whose permissions does, or none of whose does,
     *                                    read personal data; null for both.
     * @param  ?bool  $outlivesMaker  Only keys that have, or have not, outlived their maker; null for both.
     * @return Page<IntegrationKey>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?bool $quiet, ?bool $revoked, ?bool $readsPersonalData, ?bool $outlivesMaker): Page|Refusal
    {
        $query = IntegrationKey::query();
        if ($revoked !== null) {
            $revoked ? $query->whereNotNull('revoked_at') : $query->whereNull('revoked_at');
        }
        if ($quiet !== null) {
            $query = $this->health->whereQuiet($query, $quiet);
        }
        if ($readsPersonalData !== null) {
            $personal = array_values(array_map(static fn (Permission $permission): string => $permission->value, array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->readsPersonalData())));
            $anyPersonal = static function (Builder $any) use ($personal): void {
                foreach ($personal as $permission) {
                    $any->orWhereJsonContains('permissions', $permission);
                }
            };
            $readsPersonalData ? $query->where($anyPersonal) : $query->whereNot($anyPersonal);
        }
        if ($outlivesMaker !== null) {
            // Whether a key outlives its maker is the permission function's matter and not a column, so it
            // is asked of each key; there are few keys.
            $outliving = [];
            foreach (IntegrationKey::query()->orderBy('id')->get()->all() as $key) {
                if ($this->outlivesMaker($key)) {
                    $outliving[] = $key->id;
                }
            }
            $outlivesMaker ? $query->whereIn('id', $outliving) : $query->whereNotIn('id', $outliving);
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderByDesc('id');

        /** @var Page<IntegrationKey>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * The live frontend's keys that carry a name, in the order they were made: the keys whose holder may
     * state callers' addresses.
     *
     * @param  string  $name  The name, exactly.
     * @return list<IntegrationKey>
     */
    public function liveFrontendKeysNamed(string $name): array
    {
        $now = $this->now();
        $keys = IntegrationKey::query()->where('name', $name)->whereNull('revoked_at')->orderBy('id')->get()->all();

        return array_values(array_filter($keys, static fn (IntegrationKey $key): bool => $key->isLiveAt($now) && $key->kind() === IntegrationKeyKind::Frontend));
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
     * What a live key holds of what it was given, by its kind.
     *
     * @param  IntegrationKey  $key  A live key.
     * @return list<Permission>
     */
    private function stillHeld(IntegrationKey $key): array
    {
        return $key->kind() === IntegrationKeyKind::General ? $this->makerGives($key) : $key->givenPermissions();
    }

    /**
     * Of what a key was given, what its maker gives it now: nothing while the maker is suspended or gone.
     * A maker merged into another record is the person kept (MEM-14, R73).
     *
     * @param  IntegrationKey  $key  The key.
     * @return list<Permission>
     */
    private function makerGives(IntegrationKey $key): array
    {
        $maker = $this->maker($key);
        if ($maker === null || $this->suspensions->isSuspended($maker)) {
            return [];
        }
        $holdings = $this->holdings->of($maker->id);

        return array_values(array_filter($key->givenPermissions(), static fn (Permission $permission): bool => $holdings->gives($permission)));
    }

    /**
     * The person kept for each maker of some keys who was merged into another record, as an answer names
     * them (R73).
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return array<string, string> A merged maker's id to the kept person's id.
     */
    public function keptMakers(array $keys): array
    {
        return $this->people->keptFor(array_values(array_unique(array_map(static fn (IntegrationKey $key): string => $key->made_by_person, $keys))));
    }

    /**
     * The person who made a key, as the record kept where they were merged into another.
     *
     * @param  IntegrationKey  $key  The key.
     */
    public function maker(IntegrationKey $key): ?Person
    {
        $made = $key->made_by_person;

        return $this->people->find($this->people->keptFor([$made])[$made] ?? $made);
    }

    /**
     * The key read again inside the transaction, locked until it ends; null when it is gone.
     *
     * @param  IntegrationKey  $key  The copy read before the transaction.
     */
    private function locked(IntegrationKey $key): ?IntegrationKey
    {
        return IntegrationKey::query()->whereKey($key->id)->lockForUpdate()->first();
    }

    /**
     * Whether any of these permissions reads personal data.
     *
     * @param  list<Permission>  $permissions  The permissions.
     */
    private static function readsPersonalData(array $permissions): bool
    {
        return array_filter($permissions, static fn (Permission $permission): bool => $permission->readsPersonalData()) !== [];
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
