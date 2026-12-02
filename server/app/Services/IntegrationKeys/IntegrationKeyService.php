<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\HookAnnouncer;
use App\Contracts\IntegrationKeys\KeySecretCheck;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Resources\Reference;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\Access\ToolSessions;
use App\Services\Hardware\HardwareChanges;
use App\Services\Hooks\HardwareSubscriptions;
use App\Services\Permissions\RoleHoldings;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\RequestMemo;
use App\Support\Api\StandardRefusals;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevelopmentCredentials;
use App\Support\IntegrationKeys\AllowedNetworks;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\IntegrationKeys\KeyText;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\PersonHoldings;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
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
 * Revoking it ends it now, and every tool session it opened that is still open; a revoked key, like one
 * past its end, is refused at its next call. Making a
 * key announces `integrationKey.created`, replacing it `integrationKey.replaced` and revoking it
 * `integrationKey.revoked`, each in the transaction of the change and each naming the key's maker; a key
 * made is announced with whether it reads personal data and whether it signs people in (`firstParty`),
 * each of which the board is told of (D127).
 * Revoking, replacing and changing read the key again under a lock inside their transaction and decide
 * from that copy, so two at once never both act on a key. What a maker may give a key is
 * {@see KeyGrantRules}' answer, asked before these write.
 *
 * A key's type follows from its permissions ({@see IntegrationKeyType::of()}), and is never stored apart.
 * A key may be tied to a piece of hardware when it is made, a device's key ({@see makeTied()}), which a
 * piece holds one of at a time while it works; the link is kept when the key is replaced. What a
 * key holds, and whether it has outlived its maker, are derived at each call (R71, R239) and decided in
 * {@see KeyStanding} alone, from what this service reads of the key and its maker: a working key that has
 * outlived its maker goes on working with what it was given and is listed for a system admin to replace or
 * revoke (PRM-8, PRM-12); a key that can no longer be used has outlived nobody.
 *
 * A frontend's key that holds the mark of a first-party frontend names the one registered client it
 * serves, given when it is made and never changed, and no other key names one (API-17, API-13): making a
 * key that breaks that throws, since the rules a maker answers to ({@see KeyGrantRules}) come first.
 *
 * A development environment or a browser stage makes its frontend's key with a text it already names
 * ({@see makeKnown()}); that is refused in production, where a key's text comes only from the random
 * source. Outside development a development key, whose text the repository holds, is no live key
 * whatever its row says ({@see DevelopmentCredentials}), so a database that had the samples loaded and is
 * later served as production keeps no key anyone can read.
 */
final readonly class IntegrationKeyService
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** What a presented secret is compared with when its short id names no key, so both paths do the same work. */
    private const string NO_KEY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /** The request's memo of each key found, by its public id. */
    private const string FOUND_AREA = self::class.'::find';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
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
     * @param  DevelopmentCredentials  $development  The development keys, refused outside development.
     * @param  ToolSessions  $sessions  Ends the open tool sessions of a key revoked.
     * @param  RequestMemo  $memo  Keeps the key a call came with for a request that only reads, so a later step that finds it by its id reads it no more.
     * @param  HardwareSubscriptions  $hardwareSubscriptions  Keys the own subscription of the hardware a key is tied to.
     * @param  HardwareChanges  $hardwareChanges  Announces a change of a key tied to hardware, and ends what a revoked one made possible.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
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
        private DevelopmentCredentials $development,
        private ToolSessions $sessions,
        private RequestMemo $memo,
        private HardwareSubscriptions $hardwareSubscriptions,
        private HardwareChanges $hardwareChanges,
    ) {}

    /**
     * Make a key. Its permissions have passed {@see KeyGrantRules}; the caller has its actor set.
     *
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  ?\DateTimeImmutable  $expiresAt  When it stops working; null for no end.
     * @param  ?int  $heartbeatIntervalSeconds  How often it is expected to call at least; null for no expectation.
     * @param  PublicId  $madeBy  The person making it.
     * @param  ?string  $clientId  The public id of the registered client a marked frontend's key serves;
     *                             null for any other key.
     * @param  ?AllowedNetworks  $allowedNetworks  Where it may be used from; null for anywhere.
     *
     * @throws \InvalidArgumentException When the permissions fit no type, or a client is named for a key
     *                                   without the mark or none for a key with it.
     */
    public function make(string $name, array $permissions, ?\DateTimeImmutable $expiresAt, ?int $heartbeatIntervalSeconds, PublicId $madeBy, ?string $clientId = null, ?AllowedNetworks $allowedNetworks = null): MadeKey
    {
        $text = new KeyText($this->randomText(KeyText::SHORT_ID_LENGTH), $this->randomText(KeyText::SECRET_LENGTH));
        $made = $this->saveNew($text, $name, $permissions, $expiresAt, $heartbeatIntervalSeconds, $madeBy, $clientId, null, $allowedNetworks);
        if ($made instanceof Refusal) {
            throw new \LogicException('A key tied to no hardware is never refused.');
        }

        return $made;
    }

    /**
     * Make a key tied to a piece of hardware, a device's key (HW-3, HW-4): as {@see make()}, with the
     * piece's row locked in the same transaction, so of two makings at once for one piece one is refused.
     * What it is given, its pace, its end and its networks are what was sent; nothing is filled in. Its
     * permissions have passed {@see KeyGrantRules}, and the caller's hold on `access.hardware.edit` for
     * the piece was asked; the caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece, as read before the transaction.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  ?\DateTimeImmutable  $expiresAt  When it stops working; null for no end.
     * @param  ?int  $heartbeatIntervalSeconds  How often it is expected to call at least; null for no expectation.
     * @param  PublicId  $madeBy  The person making it.
     * @param  ?string  $clientId  The public id of the registered client a marked frontend's key serves;
     *                             null for any other key.
     * @param  ?AllowedNetworks  $allowedNetworks  Where it may be used from; null for anywhere.
     * @return MadeKey|Refusal The key, or a refusal with code `unknownReference` naming `hardwareId` for a
     *                         piece retired or gone by the time it is locked, or `takenByAnother` while it
     *                         holds a working key.
     *
     * @throws \InvalidArgumentException When the permissions fit no type, or a client is named for a key
     *                                   without the mark or none for a key with it.
     */
    public function makeTied(Hardware $hardware, string $name, array $permissions, ?\DateTimeImmutable $expiresAt, ?int $heartbeatIntervalSeconds, PublicId $madeBy, ?string $clientId = null, ?AllowedNetworks $allowedNetworks = null): MadeKey|Refusal
    {
        $text = new KeyText($this->randomText(KeyText::SHORT_ID_LENGTH), $this->randomText(KeyText::SECRET_LENGTH));

        return $this->saveNew($text, $name, $permissions, $expiresAt, $heartbeatIntervalSeconds, $madeBy, $clientId, $hardware, $allowedNetworks);
    }

    /**
     * The refusal of a key for a piece of hardware that is not on record, is retired or is out of the
     * caller's reach: the body step's own refusal of an id of none, so that the three read alike.
     */
    public static function unknownHardware(): Refusal
    {
        return ResolveInputIds::unknown('hardwareId');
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
     * @param  ?string  $clientId  The public id of the registered client a marked frontend's key serves;
     *                             null for any other key.
     * @param  ?Hardware  $hardware  The piece of hardware the key is tied to, which holds no working key;
     *                               null for none.
     * @param  ?int  $heartbeatIntervalSeconds  How often it is expected to call at least; null for no expectation.
     * @param  ?AllowedNetworks  $allowedNetworks  Where it may be used from; null for anywhere.
     *
     * @throws \LogicException In production, where every key's text comes from the random source, and for
     *                         a piece of hardware retired or holding a working key.
     * @throws \InvalidArgumentException When the permissions fit no type, or a client is named for a key
     *                                   without the mark or none for a key with it.
     */
    public function makeKnown(#[\SensitiveParameter] KeyText $text, string $name, array $permissions, PublicId $madeBy, ?string $clientId = null, ?Hardware $hardware = null, ?int $heartbeatIntervalSeconds = null, ?AllowedNetworks $allowedNetworks = null): MadeKey
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('A key with a given text is made only in development and in a test run.');
        }
        $made = $this->saveNew($text, $name, $permissions, null, $heartbeatIntervalSeconds, $madeBy, $clientId, $hardware, $allowedNetworks);
        if ($made instanceof Refusal) {
            throw new \LogicException('A key of a given text is tied only to hardware in use that holds no working key.');
        }

        return $made;
    }

    /**
     * Save a new key with its text and announce it, in one transaction.
     *
     * @param  KeyText  $text  The key's text.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it is given, each once.
     * @param  ?\DateTimeImmutable  $expiresAt  When it stops working; null for no end.
     * @param  ?int  $heartbeatIntervalSeconds  How often it is expected to call at least; null for no expectation.
     * @param  PublicId  $madeBy  The person making it.
     * @param  ?string  $clientId  The client a marked frontend's key serves; null for any other key.
     * @param  ?Hardware  $hardware  The piece of hardware the key is tied to, as read before the
     *                               transaction; null for none.
     * @param  ?AllowedNetworks  $allowedNetworks  Where it may be used from; null for anywhere.
     * @return MadeKey|Refusal A refusal only for a key tied to hardware: with code `unknownReference` for
     *                         a piece retired or gone by the time it is locked, or `takenByAnother` while
     *                         it holds a working key.
     *
     * @throws \InvalidArgumentException When the permissions fit no type, or a client is named for a key
     *                                   without the mark or none for a key with it.
     * @throws \LogicException When the client named is not registered, or was removed, by the time its
     *                         row is held: its maker asks {@see KeyGrantRules::clientFor()} in the same
     *                         transaction first, which holds the row.
     */
    private function saveNew(#[\SensitiveParameter] KeyText $text, string $name, array $permissions, ?\DateTimeImmutable $expiresAt, ?int $heartbeatIntervalSeconds, PublicId $madeBy, ?string $clientId, ?Hardware $hardware, ?AllowedNetworks $allowedNetworks): MadeKey|Refusal
    {
        $type = IntegrationKeyType::of($permissions);
        if ($type === null) {
            throw new \InvalidArgumentException('A frontend\'s key holds system.callerAddress.state, alone or with system.signIn.pass, and nothing else (API-17).');
        }
        if (IntegrationKeyType::marked($permissions) !== ($clientId !== null)) {
            throw new \InvalidArgumentException('A key with system.signIn.pass names the one client it serves, and no other key names one (API-17).');
        }

        return $this->connections->connection()->transaction(function () use ($text, $name, $type, $permissions, $expiresAt, $heartbeatIntervalSeconds, $madeBy, $clientId, $hardware, $allowedNetworks): MadeKey|Refusal {
            $refused = $hardware === null ? null : $this->tyingRefusal($hardware);
            if ($refused !== null) {
                return $refused;
            }
            if ($clientId !== null && Client::query()->where('public_id', $clientId)->where('revoked', false)->sharedLock()->first() === null) {
                throw new \LogicException('A key names a client that is registered and not removed, read in the transaction that makes it (API-17).');
            }
            $key = new IntegrationKey([
                'short_code' => $text->shortId,
                'name' => $name,
                'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
                'secret_hash' => $text->secretHash(),
                'expires_at' => $expiresAt,
                'heartbeat_interval_seconds' => $heartbeatIntervalSeconds,
                'made_by_person' => $madeBy->value,
                'client_id' => $clientId,
                'revoked_at' => null,
                'hardware_id' => $hardware?->id,
                'allowed_networks' => $allowedNetworks?->toStored(),
            ]);
            $key->save();
            if ($hardware !== null) {
                // The piece's own subscription takes the secret worked out from this text, the one moment it is held (HW-7).
                $this->hardwareSubscriptions->keyed($hardware->id, $text);
                $this->hardwareChanges->keyChanged($hardware->id);
            }
            $this->hooks->announce(HookName::IntegrationKeyCreated, [
                'integrationKeyId' => $key->public_id,
                'type' => $type->value,
                'readsPersonalData' => self::readsPersonalData($permissions),
                'firstParty' => IntegrationKeyType::marked($permissions),
                'madeByPersonId' => $madeBy->value,
            ]);

            return new MadeKey($key, $text);
        });
    }

    /**
     * Lock a piece of hardware a key is to be tied to, inside the transaction that makes the key, and say
     * why the key may not be tied to it, where it may not. Where it may, every open tool session an earlier
     * key of the piece opened ends, as stopped, since a key past its end cannot end it itself (ACC-9).
     *
     * @param  Hardware  $hardware  The piece, as read before the transaction.
     * @return ?Refusal A refusal with code `unknownReference` for a piece retired or gone, or
     *                  `takenByAnother` while it holds a working key; null where the key may be tied to it.
     */
    private function tyingRefusal(Hardware $hardware): ?Refusal
    {
        $locked = Hardware::query()->whereKey($hardware->id)->lockForUpdate()->first();
        if ($locked === null || $locked->retired_at !== null) {
            return self::unknownHardware();
        }
        $now = $this->now();
        $working = IntegrationKey::query()->where('hardware_id', $locked->id)->whereNull('revoked_at')
            ->where(static fn (Builder $live): Builder => $live->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->exists();

        if ($working) {
            return new Refusal(
                RefusalCode::TakenByAnother,
                'This hardware already has a working key. Replace or revoke that key first.',
                'The hardware is tied to a key that is not revoked and not past its end; a piece holds one working key at a time.',
            );
        }
        // A key of the piece past its end cannot end the session it opened, so setting the piece up again does (ACC-9).
        $earlier = IntegrationKey::query()->where('hardware_id', $locked->id)->orderBy('id')->pluck('id')->all();
        $this->sessions->stopOpenedBy(array_values(array_map(static fn (mixed $id): int => (int) $id, $earlier)));

        return null;
    }

    /**
     * Change what was sent of a key. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changeExpectation  Whether the expectation was sent.
     * @param  ?int  $heartbeatIntervalSeconds  The new expectation, when sent; null for none.
     * @return IntegrationKey|Refusal The key as changed, or a refusal with code `notFound` for a key that
     *                                is revoked, by the time it is locked: a revoked key is history.
     */
    public function change(IntegrationKey $key, ?string $name, bool $changeExpectation, ?int $heartbeatIntervalSeconds): IntegrationKey|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($key, $name, $changeExpectation, $heartbeatIntervalSeconds): IntegrationKey|Refusal {
            $locked = $this->locked($key);
            if ($locked === null || $locked->revoked_at !== null) {
                return StandardRefusals::notFound();
            }
            if ($name !== null) {
                $locked->name = $name;
            }
            if ($changeExpectation) {
                $locked->heartbeat_interval_seconds = $heartbeatIntervalSeconds;
            }
            if ($locked->isDirty()) {
                $locked->save();
                if ($locked->hardware_id !== null) {
                    $this->hardwareChanges->keyChanged($locked->hardware_id);
                }
            }

            return $locked;
        });
    }

    /**
     * Set or clear where a key may be used from (API-22, SEC-60). The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @param  ?AllowedNetworks  $networks  Where it may be used from now; null for anywhere.
     * @return IntegrationKey|Refusal The key as it now stands, or a refusal with code `notFound` for a key
     *                                that is revoked, by the time it is locked: a revoked key is history.
     */
    public function setAllowedNetworks(IntegrationKey $key, ?AllowedNetworks $networks): IntegrationKey|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($key, $networks): IntegrationKey|Refusal {
            $locked = $this->locked($key);
            if ($locked === null || $locked->revoked_at !== null) {
                return StandardRefusals::notFound();
            }
            // Compared as settings, since the column keeps its fields in an order of its own.
            $stored = AllowedNetworks::fromStored($locked->allowed_networks);
            if ($stored === null ? $networks !== null : ! $stored->equals($networks)) {
                $locked->allowed_networks = $networks?->toStored();
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * Whether a working key, not revoked and not past its end, names the building's network in its stored
     * setting ({@see IntegrationKey::allowedNetworks()}): while one does, the building's list is not emptied
     * under it.
     */
    public function anyWorkingKeyNamesBuildingNetwork(): bool
    {
        $now = $this->now();

        return IntegrationKey::query()
            ->whereNull('revoked_at')
            ->where(static fn (Builder $live): Builder => $live->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->where('allowed_networks->'.AllowedNetworks::BUILDING_NETWORK, true)
            ->exists();
    }

    /**
     * Give a key a new secret: its old text stops working at once, and the replacer becomes its maker
     * (R71). Everything else is kept, the hardware it is tied to and its networks among them, so replacing
     * a device's key is how the device is set up again. What the replacer may hold has passed
     * {@see KeyGrantRules}; the caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @param  PublicId  $replacedBy  The person replacing it.
     * @return MadeKey|Refusal The key with its new text, or a refusal with code `notFound` for a key
     *                         that is revoked or past its end, by the time it is locked: its end is not
     *                         changed (R131), so a new text would never work.
     */
    public function replace(IntegrationKey $key, PublicId $replacedBy): MadeKey|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($key, $replacedBy): MadeKey|Refusal {
            $locked = $this->locked($key);
            if ($locked === null || ! $locked->isLiveAt($this->now())) {
                return StandardRefusals::notFound();
            }
            $text = new KeyText($locked->short_code, $this->randomText(KeyText::SECRET_LENGTH));
            $locked->secret_hash = $text->secretHash();
            $locked->made_by_person = $replacedBy->value;
            $locked->save();
            if ($locked->hardware_id !== null) {
                // A new text, a new secret: the piece works it out from the key it is given (HW-7).
                $this->hardwareSubscriptions->keyed($locked->hardware_id, $text);
                $this->hardwareChanges->keyChanged($locked->hardware_id);
            }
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
     * locked, is left as it is and not announced again. Every tool session the key opened that is still
     * open ends now, as stopped, in the same transaction, since a reader whose key no longer works cannot
     * end it itself (ACC-9): the sessions are ended before the key's row is locked, the tools' rows first,
     * in the order the access check takes them. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     */
    public function revoke(IntegrationKey $key): void
    {
        $this->connections->connection()->transaction(function () use ($key): void {
            $this->sessions->stopOpenedBy([$key->id]);
            $locked = $this->locked($key);
            if ($locked === null || $locked->revoked_at !== null) {
                return;
            }
            $locked->revoked_at = $this->now();
            $locked->save();
            if ($locked->hardware_id !== null) {
                // Its subscription and an admin's unlock end with it (HW-6, HW-16).
                $this->hardwareChanges->keyRevoked($locked->hardware_id);
            }
            $this->hooks->announce(HookName::IntegrationKeyRevoked, ['integrationKeyId' => $locked->public_id, 'madeByPersonId' => $locked->made_by_person]);
        });
    }

    /**
     * Whether a key is revoked now, its row read again and held in share mode until the caller's
     * transaction ends, so no revoke commits under the caller: the access check asks it after it has taken
     * a tool's row, in the order a revoke takes them ({@see revoke()}).
     *
     * @param  IntegrationKey  $key  The key, as it was read before.
     */
    public function isRevokedForShare(IntegrationKey $key): bool
    {
        return IntegrationKey::query()->whereKey($key->id)->sharedLock()->value('revoked_at') !== null;
    }

    /**
     * A key by its public id, revoked or not.
     *
     * @param  string  $publicId  The id as a path gave it.
     */
    public function find(string $publicId): ?IntegrationKey
    {
        $read = static fn (): ?IntegrationKey => IntegrationKey::query()->where('public_id', $publicId)->first();
        $key = $this->memo->one(self::FOUND_AREA, $publicId, $read);
        // A record a step changed and did not save is never answered to the next: it is read again.
        if ($key !== null && $key->isDirty()) {
            $key = $read();
            $this->memo->put(self::FOUND_AREA, $publicId, $key);
        }

        return $key;
    }

    /**
     * What a notice calls a key: what its admin called it, and for a key that signs people in, the name
     * of the client it serves beside it, removed or not.
     *
     * @param  string  $publicId  The key's public id.
     * @return ?string Null for a key not on file.
     */
    public function shownName(string $publicId): ?string
    {
        $key = $this->find($publicId);
        if ($key === null || $key->client_id === null) {
            return $key?->name;
        }
        $client = Client::query()->where('public_id', $key->client_id)->value('name');

        return is_string($client) ? "{$key->name}, for the client {$client}" : $key->name;
    }

    /**
     * A key by its short id, revoked or not: a short id, once given, is never given again.
     *
     * @param  string  $shortId  The short id, as a key's text carries it.
     */
    public function withShortId(string $shortId): ?IntegrationKey
    {
        return IntegrationKey::query()->where('short_code', $shortId)->first();
    }

    /**
     * The reference to a key by its row key, revoked or not: what an answer gives for a key that a record
     * keeps as who did an act (API-4, API-22).
     *
     * @param  ?int  $rowKey  The row key; null for none.
     * @return ?Reference Null for none, and for a key not on file.
     */
    public function referenceOf(?int $rowKey): ?Reference
    {
        return $rowKey === null ? null : Reference::ofAny(IntegrationKey::query()->whereKey($rowKey)->first(['id', 'public_id', 'name']));
    }

    /**
     * The public ids of some keys by their row keys, revoked or not, read in one statement: what an answer
     * gives for a key that a record keeps as who did an act (API-22).
     *
     * @param  list<?int>  $rowKeys  The row keys; a null among them is passed over.
     * @return array<int, PublicId> By the key's row key.
     */
    public function publicIdsOf(array $rowKeys): array
    {
        $keys = array_values(array_unique(array_filter($rowKeys, static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $ids = [];
        foreach (IntegrationKey::query()->whereKey($keys)->get() as $key) {
            $ids[$key->id] = $key->publicId();
        }

        return $ids;
    }

    /**
     * The references to keys by their row keys, revoked or not, read in one statement, for answers that name the
     * key that made or changed each of their records (docs/design.md API-4).
     *
     * @param  list<?int>  $rowKeys  The row keys; a null among them is passed over.
     * @return array<int, Reference> By the key's row key.
     */
    public function referencesOf(array $rowKeys): array
    {
        $keys = array_values(array_unique(array_filter($rowKeys, static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $references = [];
        foreach (IntegrationKey::query()->whereKey($keys)->get(['id', 'public_id', 'name']) as $key) {
            $references[$key->id] = Reference::of($key);
        }

        return $references;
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
     * constant time, not revoked, not past its end, and not a development key outside development.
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
        if ($key === null || ! $matches || ! $key->isLiveAt($this->now()) || $this->development->refusesKey($presented)) {
            return null;
        }
        $this->memo->put(self::FOUND_AREA, $key->public_id, $key);

        return $key;
    }

    /**
     * What a key holds now (R71), as {@see KeyStanding} decides it: nothing once it is revoked or past its
     * end; while it is live, what it was given, whatever becomes of its maker (PRM-12), narrowed by the
     * hardware it is tied to where it is.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    public function heldBy(PublicId $integrationKeyId): array
    {
        return $this->keyAndStanding($integrationKeyId)[1]->held ?? [];
    }

    /**
     * A key by its id, revoked or not, and where it stands now ({@see KeyStanding}), for a caller that
     * needs both, such as the permission function's reading of where a key tied to hardware holds.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return ?array{0: IntegrationKey, 1: KeyStanding} Null for a key not on file, or before the keys'
     *                                                   table is there.
     */
    public function keyAndStanding(PublicId $integrationKeyId): ?array
    {
        try {
            $key = $this->find($integrationKeyId->value);
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return null;
            }

            throw $exception;
        }

        return $key === null ? null : [$key, $this->standingOf($key)];
    }

    /**
     * Each of some keys by its id, revoked or not, with what it holds now as {@see KeyStanding} decides it
     * and the type of the hardware it is tied to, read in two statements however many: the keys, and their
     * hardware. A key holds what it was given whatever becomes of its maker, so no maker is read.
     *
     * @param  list<PublicId>  $integrationKeyIds  The keys' ids.
     * @return array<string, array{0: IntegrationKey, 1: list<Permission>, 2: ?HardwareType}> By the key's
     *                                                                                        id; a key not on file is left out.
     */
    public function heldByEach(array $integrationKeyIds): array
    {
        $ids = array_values(array_unique(array_map(static fn (PublicId $id): string => $id->value, $integrationKeyIds)));
        $keys = $ids === [] ? [] : array_values(IntegrationKey::query()->whereIn('public_id', $ids)->get()->all());
        $shapes = $this->hardwareShapes($keys);
        $now = $this->now();
        $held = [];
        foreach ($keys as $key) {
            $state = self::stateOf($key, $now);
            [$hardwareType, $layout] = $shapes[$key->hardware_id ?? 0] ?? [null, ''];
            $held[$key->public_id] = [$key, KeyStanding::heldOf($state, $key->givenPermissions(), $hardwareType, $layout), $hardwareType];
        }

        return $held;
    }

    /**
     * Where a key stands now ({@see KeyStanding}): whether it is accepted, what it holds, and whether it
     * has outlived its maker.
     *
     * @param  IntegrationKey  $key  The key, revoked or not.
     */
    public function standingOf(IntegrationKey $key): KeyStanding
    {
        return $this->standingsOf([$key])[$key->id];
    }

    /**
     * Where each of some keys stands now ({@see KeyStanding}), each distinct maker read once: who they
     * are now, where they were merged into another record (MEM-14, R73), whether they are suspended, and
     * what their roles give.
     *
     * @param  list<IntegrationKey>  $keys  The keys, revoked or not.
     * @param  ?array<int, ?Person>  $makers  Each key's maker, as {@see makersOf()} answers, where it was
     *                                        read already; null to read it.
     * @return array<int, KeyStanding> By the key's row key.
     */
    public function standingsOf(array $keys, ?array $makers = null): array
    {
        $now = $this->now();
        $makers ??= $this->makersOf($keys);
        /** @var array<int, ?PersonHoldings> $holdings By the maker's row key. */
        $holdings = [];
        $standings = [];
        $shapes = $this->hardwareShapes($keys);
        foreach ($keys as $key) {
            $state = self::stateOf($key, $now);
            $maker = $makers[$key->id] ?? null;
            if ($state === IntegrationKeyState::Working && $maker !== null && ! array_key_exists($maker->id, $holdings)) {
                $holdings[$maker->id] = $this->suspensions->isSuspended($maker) ? null : $this->holdings->of($maker->id);
            }
            $makerHolds = $state === IntegrationKeyState::Working && $maker !== null ? $holdings[$maker->id] : null;
            [$hardwareType, $layout] = $shapes[$key->hardware_id ?? 0] ?? [null, ''];
            $standings[$key->id] = KeyStanding::of($state, $key->type(), $key->givenPermissions(), $makerHolds, $hardwareType, $layout);
        }

        return $standings;
    }

    /**
     * Whether a key is accepted at a moment: revoked, past its end, or working.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  CarbonImmutable  $now  The moment.
     */
    private static function stateOf(IntegrationKey $key, CarbonImmutable $now): IntegrationKeyState
    {
        return match (true) {
            $key->revoked_at !== null => IntegrationKeyState::Revoked,
            ! $key->isLiveAt($now) => IntegrationKeyState::Ended,
            default => IntegrationKeyState::Working,
        };
    }

    /**
     * The type of each hardware some keys are tied to, and the layout set on its record, which together
     * narrow what such a key holds (HW-9, HW-11), read in one statement for all of them.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return array<int, array{0: HardwareType, 1: string}> By the hardware's row key: its type, and its
     *                                                       layout, empty for none.
     */
    private function hardwareShapes(array $keys): array
    {
        $hardwareIds = array_values(array_unique(array_filter(array_map(static fn (IntegrationKey $key): ?int => $key->hardware_id, $keys), static fn (?int $id): bool => $id !== null)));
        if ($hardwareIds === []) {
            return [];
        }
        $types = [];
        foreach (Hardware::query()->whereIn('id', $hardwareIds)->get(['id', 'type', 'screen_layout']) as $hardware) {
            $types[$hardware->id] = [$hardware->typeOf(), $hardware->screen_layout ?? ''];
        }

        return $types;
    }

    /**
     * Who made each of some keys, as the person kept where they were merged into another record (MEM-14,
     * R73), each distinct maker read once.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return array<int, ?Person> By the key's row key; null where the maker is gone.
     */
    public function makersOf(array $keys): array
    {
        $kept = $this->keptMakers($keys);
        $people = [];
        $makers = [];
        foreach ($keys as $key) {
            $makerId = $kept[$key->made_by_person] ?? $key->made_by_person;
            if (! array_key_exists($makerId, $people)) {
                $people[$makerId] = $this->people->find($makerId);
            }
            $makers[$key->id] = $people[$makerId];
        }

        return $makers;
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
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $this->listQuery($quiet, $revoked, $readsPersonalData, $outlivesMaker);

        /** @var Page<IntegrationKey>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * A key's neighbors in the list as the same filters keep it, read from the same query as a page of it
     * ({@see self::page()}): the keys on either side of it, its place and the total. A key the filters do not
     * keep keeps its place by its row key and is answered as not in the list.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  ?bool  $quiet  Only keys that have, or have not, gone quiet; null for both.
     * @param  ?bool  $revoked  Only keys that are, or are not, revoked; null for both.
     * @param  ?bool  $readsPersonalData  Only keys one of whose permissions does, or none of whose does,
     *                                    read personal data; null for both.
     * @param  ?bool  $outlivesMaker  Only keys that have, or have not, outlived their maker; null for both.
     * @return Neighbors<IntegrationKey>
     */
    public function neighbors(IntegrationKey $key, ?bool $quiet, ?bool $revoked, ?bool $readsPersonalData, ?bool $outlivesMaker): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($quiet, $revoked, $readsPersonalData, $outlivesMaker);

        /** @var Neighbors<IntegrationKey> */
        return $this->pager->neighbors($query, $key);
    }

    /**
     * The query of every key the list's filters keep, the newest first. The list pages it, and the keys'
     * report reads its rows through it (docs/design.md REP-3), so a view of the list keeps to what the
     * list does.
     *
     * @param  ?bool  $quiet  Only keys that have, or have not, gone quiet; null for both.
     * @param  ?bool  $revoked  Only keys that are, or are not, revoked; null for both.
     * @param  ?bool  $readsPersonalData  Only keys one of whose permissions does, or none of whose does,
     *                                    read personal data; null for both.
     * @param  ?bool  $outlivesMaker  Only keys that have, or have not, outlived their maker; null for both.
     * @return Builder<IntegrationKey>
     */
    public function listQuery(?bool $quiet, ?bool $revoked, ?bool $readsPersonalData, ?bool $outlivesMaker): Builder
    {
        $query = IntegrationKey::query();
        if ($revoked !== null) {
            $revoked ? $query->whereNotNull('revoked_at') : $query->whereNull('revoked_at');
        }
        if ($quiet !== null) {
            $query = $this->health->whereQuiet($query, $quiet);
        }
        if ($readsPersonalData !== null) {
            $personal = array_map(static fn (Permission $permission): string => $permission->value, KeyStanding::personalDataPermissions());
            $anyPersonal = static function (Builder $any) use ($personal): void {
                foreach ($personal as $permission) {
                    $any->orWhereJsonContains('permissions', $permission);
                }
            };
            $readsPersonalData ? $query->where($anyPersonal) : $query->whereNot($anyPersonal);
        }
        if ($outlivesMaker !== null) {
            // Whether a key outlives its maker is the permission function's matter and not a column, so it
            // is decided for the keys the other filters leave that are not revoked, each maker read once.
            $candidates = array_values($query->clone()->whereNull('revoked_at')->orderBy('id')->get()->all());
            $outliving = [];
            foreach ($this->standingsOf($candidates) as $rowId => $standing) {
                if ($standing->outlivesMaker) {
                    $outliving[] = $rowId;
                }
            }
            $outlivesMaker ? $query->whereIn('id', $outliving) : $query->whereNotIn('id', $outliving);
        }

        return $query->orderByDesc('id');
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
        return array_values(array_filter($this->liveFrontendKeys(), static fn (IntegrationKey $key): bool => $key->name === $name));
    }

    /**
     * Every live frontend's key, whatever it is called, in the order they were made: the keys whose
     * holders may state callers' addresses.
     *
     * @return list<IntegrationKey>
     */
    public function liveFrontendKeys(): array
    {
        $now = $this->now();
        $keys = IntegrationKey::query()->whereNull('revoked_at')->whereJsonContains('permissions', Permission::SystemCallerAddressState->value)->orderBy('id')->get()->all();

        return array_values(array_filter($keys, static fn (IntegrationKey $key): bool => $key->isLiveAt($now) && $key->type() === IntegrationKeyType::Frontend));
    }

    /**
     * The live keys that name a registered client as the one they serve, in the order they were made:
     * the first-party frontend's keys of that client.
     *
     * @param  string  $clientId  The client's public id.
     * @return list<IntegrationKey>
     */
    public function liveKeysServing(string $clientId): array
    {
        $now = $this->now();
        $keys = IntegrationKey::query()->whereNull('revoked_at')->where('client_id', $clientId)->orderBy('id')->get()->all();

        return array_values(array_filter($keys, static fn (IntegrationKey $key): bool => $key->isLiveAt($now)));
    }

    /**
     * Whether any live frontend's key holds the mark of a first-party frontend and names the client it
     * serves (API-13, API-17): whether people sign in on a frontend's own pages, where a passkey made on
     * the server's pages does not work.
     */
    public function anyMarkedKeyLive(): bool
    {
        foreach ($this->liveFrontendKeys() as $key) {
            if ($key->client_id !== null && IntegrationKeyType::marked($key->givenPermissions())) {
                return true;
            }
        }

        return false;
    }

    /**
     * The keys that are expected to call and are not revoked, in the order they were made.
     *
     * @return list<IntegrationKey>
     */
    public function expected(): array
    {
        return array_values(IntegrationKey::query()->whereNotNull('heartbeat_interval_seconds')->whereNull('revoked_at')->orderBy('id')->get()->all());
    }

    /**
     * The person kept for each maker of some keys who was merged into another record, as an answer names
     * them (R73).
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return array<string, string> A merged maker's id to the kept person's id.
     */
    private function keptMakers(array $keys): array
    {
        return $this->people->keptFor(array_values(array_unique(array_map(static fn (IntegrationKey $key): string => $key->made_by_person, $keys))));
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
     * Whether a key given these permissions reads personal data ({@see KeyStanding::readsPersonalData()}).
     *
     * @param  list<Permission>  $permissions  The permissions.
     */
    private static function readsPersonalData(array $permissions): bool
    {
        return KeyStanding::readsPersonalData($permissions);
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
