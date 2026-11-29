<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\HookAnnouncer;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Hooks\WebhookSubscription;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Hooks\AddedSubscription;
use App\Support\Hooks\ChangedSubscription;
use App\Support\Hooks\HookSecretOfKey;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The outgoing webhook subscriptions (docs/design.md INT-8, SEC-4): the one place they are made, found,
 * listed, changed and removed, and where a subscription's signing secret is made and read.
 *
 * A secret is 32 bytes from the system's random source, written as hexadecimal, shown once when the
 * subscription is made or its address changed, which makes a new one, kept only encrypted through the
 * keyring, for its own purpose, and erased when the subscription is removed. Only a
 * subscription that holds is found, listed or changed: one that was removed is history, read in the audit
 * trail and its delivery log. Whether a caller may mark a subscription as carrying personal data, and
 * whether its address may be called, are asked before these are; they only write.
 *
 * Making a subscription, each change that changes something, and removing one are announced as
 * `webhookSubscription.changed` in the same transaction (D127, INT-8): the subscription's id, whether it
 * was just made, whether it was removed, whether it carries personal data now, and whether personal data
 * now goes to an address it did not go to before, which is when the board is told. That is a new
 * subscription that carries it, a new address for one that carries it, and one that starts to carry it;
 * never a removal. The fields that changed are named as the API names them. A change reads the row again
 * under its lock before it works out what changed, so two changes at once each see the other's.
 *
 * A piece of hardware's own subscription (HW-7) is kept here too, by its own three writes
 * ({@see keyHardware()}, {@see placeHardware()}, {@see removeHardware()}), none of which is announced. It
 * chooses `hardware.changed` alone and is delivered only the hooks that name its piece
 * ({@see listeningTo()}). It is not among the subscriptions admins make: finding one by its id, the list and
 * its neighbors leave it out, and its secret is re-encrypted with the rest.
 */
final readonly class WebhookSubscriptions
{
    /** The bytes of a signing secret. */
    private const int SECRET_BYTES = 32;

    /** The API's name of each column a change can change, as a hook names the fields that changed. */
    private const array CHANGED_FIELDS = ['address' => 'address', 'hooks' => 'hooks', 'carries_personal_data' => 'carriesPersonalData'];

    /**
     * @param  Keyring  $keyring  Encrypts and decrypts each signing secret.
     * @param  RandomSource  $random  Makes each signing secret.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the list.
     * @param  HookAnnouncer  $hooks  Announces a subscription made or changed.
     */
    public function __construct(
        private Keyring $keyring,
        private RandomSource $random,
        private ClockInterface $clock,
        private CursorPager $pager,
        private HookAnnouncer $hooks,
    ) {}

    /**
     * The purpose signing secrets are encrypted for (SEC-64).
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose('webhookSigning', 1);
    }

    /**
     * Subscribe an address. The caller is inside the operation's transaction, with its actor set.
     *
     * @param  string  $address  The outside address, already checked.
     * @param  list<HookName>  $hooks  The hooks it chose, at least one.
     * @param  bool  $carriesPersonalData  Whether its deliveries carry the hooks' facts.
     */
    public function add(string $address, array $hooks, bool $carriesPersonalData): AddedSubscription
    {
        $secret = bin2hex($this->random->bytes(self::SECRET_BYTES));
        $subscription = new WebhookSubscription([
            'address' => $address,
            'hooks' => self::names($hooks),
            'carries_personal_data' => $carriesPersonalData,
            'encrypted_signing_secret' => $this->keyring->encrypt(self::purpose(), $secret),
            'removed_at' => null,
        ]);
        $subscription->save();
        $this->announce($subscription, true, $carriesPersonalData, []);

        return new AddedSubscription($subscription, $secret);
    }

    /**
     * Change what was sent of a subscription. A new address gets a new signing secret in the same change
     * (R70), so whoever received at the old address cannot sign for the new one. The row is read again
     * under its lock first, and what changed is worked out from that; one removed meanwhile is answered as
     * it stands, unchanged. The caller is inside the operation's transaction, with its actor set.
     *
     * @param  WebhookSubscription  $subscription  A subscription that holds.
     * @param  ?string  $address  The new address, already checked; null to keep it.
     * @param  ?list<HookName>  $hooks  The new hooks; null to keep them.
     * @param  ?bool  $carriesPersonalData  Whether it carries personal data from now; null to keep it.
     * @param  bool  $mayExport  Whether the caller may export personal data. It is asked of the row as it
     *                           stands under its lock, so another request marking the subscription as
     *                           carrying personal data meanwhile cannot let a caller without it choose
     *                           where that data goes (INT-8, SEC-59).
     * @return ChangedSubscription|Refusal A refusal with code `exportPermissionNeeded` when the subscription
     *                                     carries personal data after the change and the caller may not export it.
     */
    public function change(WebhookSubscription $subscription, ?string $address, ?array $hooks, ?bool $carriesPersonalData, bool $mayExport): ChangedSubscription|Refusal
    {
        $subscription = WebhookSubscription::query()->whereKey($subscription->id)->lockForUpdate()->first() ?? $subscription;
        if ($subscription->removed_at !== null) {
            return new ChangedSubscription($subscription, null);
        }
        if (($carriesPersonalData ?? $subscription->carries_personal_data) && ! $mayExport) {
            return self::exportPermissionNeeded();
        }
        $secret = null;
        $carriedBefore = $subscription->carries_personal_data;
        if ($address !== null && $address !== $subscription->address) {
            $subscription->address = $address;
            $secret = bin2hex($this->random->bytes(self::SECRET_BYTES));
            $subscription->encrypted_signing_secret = $this->keyring->encrypt(self::purpose(), $secret);
        }
        if ($hooks !== null) {
            $subscription->hooks = self::names($hooks);
        }
        if ($carriesPersonalData !== null) {
            $subscription->carries_personal_data = $carriesPersonalData;
        }
        if ($subscription->isDirty()) {
            $changed = array_values(array_intersect_key(self::CHANGED_FIELDS, $subscription->getDirty()));
            $subscription->save();
            $this->announce($subscription, false, $subscription->carries_personal_data && (! $carriedBefore || $secret !== null), $changed);
        }

        return new ChangedSubscription($subscription, $secret);
    }

    /**
     * The refusal of a subscription that would carry personal data for a caller who may not export it.
     */
    public static function exportPermissionNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::ExportPermissionNeeded,
            'A subscription that carries personal data needs the permission to export personal data.',
            'carriesPersonalData: true needs reports.reportRun.exportPersonalData (INT-8, REP-7).',
            ['carriesPersonalData' => 'This needs the permission to export personal data.'],
        );
    }

    /**
     * Remove a subscription now: nothing more is delivered to its address, and its signing secret is
     * erased in the same change (R65), which is announced. The caller is inside the operation's transaction, with its actor set.
     *
     * @param  WebhookSubscription  $subscription  A subscription that holds.
     */
    public function remove(WebhookSubscription $subscription): void
    {
        $subscription->removed_at = CarbonImmutable::instance($this->clock->now())->utc();
        $subscription->encrypted_signing_secret = null;
        $subscription->save();
        $this->announce($subscription, false, false, [], removed: true);
    }

    /**
     * A subscription an admin made that holds, by its public id; a hardware's own is not one.
     *
     * @param  string  $publicId  The id as a path gave it.
     */
    public function find(string $publicId): ?WebhookSubscription
    {
        return $this->made()->where('public_id', $publicId)->first();
    }

    /**
     * Give a piece of hardware's own subscription the secret worked out from its key, making the
     * subscription where the piece holds none: it chooses `hardware.changed` alone, carries no personal data
     * and has no address until the piece reports one. Nothing of it is announced. The caller is inside the
     * transaction that makes or replaces the key, with its actor set.
     *
     * @param  int  $hardwareKey  The piece's row key.
     * @param  string  $secret  The secret, as {@see HookSecretOfKey} works it out.
     */
    public function keyHardware(int $hardwareKey, #[\SensitiveParameter] string $secret): WebhookSubscription
    {
        $subscription = $this->holding()->where('hardware_id', $hardwareKey)->lockForUpdate()->first() ?? new WebhookSubscription([
            'address' => null,
            'hardware_id' => $hardwareKey,
            'hooks' => [HookName::HardwareChanged->value],
            'carries_personal_data' => false,
            'removed_at' => null,
        ]);
        $subscription->encrypted_signing_secret = $this->keyring->encrypt(self::purpose(), $secret);
        $subscription->save();

        return $subscription;
    }

    /**
     * Set where a piece of hardware's own subscription is delivered, as the piece's report placed it; a
     * subscription already there writes nothing. Nothing of it is announced, and the secret is kept: it
     * belongs to the key. The caller is inside a transaction, with its actor set.
     *
     * @param  int  $hardwareKey  The piece's row key.
     * @param  ?string  $address  The address, already checked; null where the piece reports no port.
     * @return bool Whether the piece holds a subscription.
     */
    public function placeHardware(int $hardwareKey, ?string $address): bool
    {
        $subscription = $this->holding()->where('hardware_id', $hardwareKey)->lockForUpdate()->first();
        if ($subscription === null) {
            return false;
        }
        if ($subscription->address !== $address) {
            $subscription->address = $address;
            $subscription->save();
        }

        return true;
    }

    /**
     * Remove a piece of hardware's own subscription, erasing its secret, as its key is revoked; a piece
     * that holds none is left as it is. Nothing of it is announced. The caller is inside a transaction,
     * with its actor set.
     *
     * @param  int  $hardwareKey  The piece's row key.
     */
    public function removeHardware(int $hardwareKey): void
    {
        $subscription = $this->holding()->where('hardware_id', $hardwareKey)->lockForUpdate()->first();
        if ($subscription === null) {
            return;
        }
        $subscription->removed_at = CarbonImmutable::instance($this->clock->now())->utc();
        $subscription->encrypted_signing_secret = null;
        $subscription->save();
    }

    /**
     * The own subscription each of some pieces of hardware holds, in one statement.
     *
     * @param  list<int>  $hardwareKeys  The pieces' row keys.
     * @return array<int, WebhookSubscription> By the piece's row key; a piece that holds none is left out.
     */
    public function ofHardware(array $hardwareKeys): array
    {
        if ($hardwareKeys === []) {
            return [];
        }
        $found = [];
        foreach ($this->holding()->whereIn('hardware_id', $hardwareKeys)->get() as $subscription) {
            $found[(int) $subscription->hardware_id] = $subscription;
        }

        return $found;
    }

    /**
     * A subscription by its row key, whether it holds or was removed: what a delivery names.
     *
     * @param  int  $rowId  The row key.
     */
    public function byRowId(int $rowId): ?WebhookSubscription
    {
        return WebhookSubscription::query()->whereKey($rowId)->first();
    }

    /**
     * The subscriptions that hold and chose a hook, in the order they were made. A piece of hardware's own
     * is among them only for a hook that names that piece, as `ids.hardwareId`.
     *
     * @param  HookName  $hook  The hook.
     * @param  ?string  $hardwareId  The public id of the piece of hardware the hook names; null for none.
     * @return list<WebhookSubscription>
     */
    public function listeningTo(HookName $hook, ?string $hardwareId = null): array
    {
        $query = $this->holding()->whereJsonContains('hooks', $hook->value)->where(static function (Builder $whose) use ($hardwareId): void {
            $whose->whereNull('hardware_id');
            if ($hardwareId !== null) {
                $whose->orWhereIn('hardware_id', static fn (QueryBuilder $piece): QueryBuilder => $piece->select('id')->from('hardware')->where('public_id', $hardwareId));
            }
        });

        return array_values($query->orderBy('id')->get()->all());
    }

    /**
     * One page of the subscriptions that hold, the newest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?bool  $carriesPersonalData  Only those that do, or do not, carry personal data; null for both.
     * @return Page<WebhookSubscription>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?bool $carriesPersonalData): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($carriesPersonalData);

        /** @var Page<WebhookSubscription>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A subscription's neighbors in the list as the same filter keeps it, read from the same query as a page
     * of it ({@see self::page()}): the subscriptions on either side of it, its place and the total. One the
     * filter does not keep keeps its place by its row key and is answered as not in the list.
     *
     * @param  WebhookSubscription  $subscription  The subscription, one that holds.
     * @param  ?bool  $carriesPersonalData  Only those that do, or do not, carry personal data; null for both.
     * @return Neighbors<WebhookSubscription>
     */
    public function neighbors(WebhookSubscription $subscription, ?bool $carriesPersonalData): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($carriesPersonalData);

        /** @var Neighbors<WebhookSubscription> */
        return $this->pager->neighbors($query, $subscription);
    }

    /**
     * A subscription's signing secret, in plain text, for signing a delivery and nothing else.
     *
     * @param  WebhookSubscription  $subscription  The subscription.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds, or the
     *                           subscription was removed and holds none.
     */
    public function signingSecret(WebhookSubscription $subscription): string
    {
        $stored = $subscription->encrypted_signing_secret ?? throw new \RuntimeException('A removed subscription has no signing secret.');

        return $this->keyring->decrypt(self::purpose(), $stored);
    }

    /**
     * Every subscription that holds whose signing secret is under keys other than the current ones, in
     * the order they were made (SEC-64). A removed one signs nothing more and is left out.
     *
     * @return list<WebhookSubscription>
     */
    public function secretsUnderOldKeys(): array
    {
        $found = [];
        foreach ($this->holding()->whereNotNull('encrypted_signing_secret')->orderBy('id')->get() as $subscription) {
            if ($this->keyring->needsReencryption(self::purpose(), (string) $subscription->encrypted_signing_secret)) {
                $found[] = $subscription;
            }
        }

        return $found;
    }

    /**
     * Encrypt one live subscription's signing secret again under the current keys, read under its row's lock.
     * The caller is inside a transaction, with its actor set; the secret itself does not change.
     *
     * @param  string  $publicId  The subscription's public id.
     * @return bool Whether it was under old keys and is now under the current ones.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    public function reencryptSecret(string $publicId): bool
    {
        $subscription = $this->holding()->where('public_id', $publicId)->lockForUpdate()->first();
        if ($subscription === null || $subscription->encrypted_signing_secret === null
            || ! $this->keyring->needsReencryption(self::purpose(), $subscription->encrypted_signing_secret)) {
            return false;
        }
        $subscription->encrypted_signing_secret = $this->keyring->encrypt(self::purpose(), $this->signingSecret($subscription));
        $subscription->save();

        return true;
    }

    /**
     * Announce a subscription made, changed or removed.
     *
     * @param  WebhookSubscription  $subscription  The subscription, saved.
     * @param  bool  $added  Whether it was just made.
     * @param  bool  $personalDataToNewAddress  Whether personal data now goes to an address it did not go to before.
     * @param  list<string>  $changedFields  The API's names of the fields that changed.
     * @param  bool  $removed  Whether it was just removed.
     */
    private function announce(WebhookSubscription $subscription, bool $added, bool $personalDataToNewAddress, array $changedFields, bool $removed = false): void
    {
        $this->hooks->announce(HookName::WebhookSubscriptionChanged, [
            'webhookSubscriptionId' => $subscription->public_id,
            'added' => $added,
            'removed' => $removed,
            'carriesPersonalData' => $subscription->carries_personal_data,
            'personalDataToNewAddress' => $personalDataToNewAddress,
        ], $changedFields);
    }

    /**
     * The query of every subscription that holds and that the list's filter keeps, the newest first: the
     * list pages it, and a subscription's place is read from it.
     *
     * @param  ?bool  $carriesPersonalData  Only those that do, or do not, carry personal data; null for both.
     * @return Builder<WebhookSubscription>
     */
    private function listQuery(?bool $carriesPersonalData): Builder
    {
        $holding = $this->made();
        if ($carriesPersonalData !== null) {
            $holding->where('carries_personal_data', $carriesPersonalData);
        }

        return $holding->orderByDesc('id');
    }

    /**
     * The subscriptions that hold and that an admin made: a hardware's own is left out.
     *
     * @return Builder<WebhookSubscription>
     */
    private function made(): Builder
    {
        return $this->holding()->whereNull('hardware_id');
    }

    /**
     * The subscriptions that hold, a hardware's own among them.
     *
     * @return Builder<WebhookSubscription>
     */
    private function holding(): Builder
    {
        return WebhookSubscription::query()->whereNull('removed_at');
    }

    /**
     * The hooks' names, each once, in the order given.
     *
     * @param  list<HookName>  $hooks  The hooks.
     * @return list<string>
     */
    private static function names(array $hooks): array
    {
        return array_values(array_unique(array_map(static fn (HookName $hook): string => $hook->value, $hooks)));
    }
}
