<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SettingType;
use App\Http\Middleware\LimitRequestTime;
use App\Models\Settings\Setting;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\MergePatch;
use App\Support\Settings\SettingChecks;
use App\Support\Settings\SettingValues;
use App\Support\Settings\SettingView;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one place a setting is stored, and where an admin reads what is stored now (docs/design.md OPS-9,
 * OPS-16, SEC-4, SEC-64).
 *
 * Every write goes through the audit path ({@see Setting}) in the caller's transaction, under a named
 * lock on the setting, and reads the row fresh inside it, so two writers of one setting go one after
 * the other and neither works from what it read before. A setting whose check reads what another writer
 * changes takes that writer's lock first, before its check ({@see SettingChecks::lockFirst()}). A value is checked against its declaration's
 * type and the part's own check before it is stored. A secret is encrypted: one declared secret, one the
 * writer asks to keep secret, and one already stored encrypted, which stays encrypted on every later
 * write. A structured setting is changed in place by {@see patch()}, which applies the change to the
 * value as stored now, never to a copy a process read earlier.
 *
 * What it answers is read from the table at the moment asked, not from the process's snapshot
 * ({@see StoredSettings}), so an admin sees the value just written.
 */
final readonly class SettingsStore
{
    /**
     * @param  SettingDeclarations  $declarations  What the parts declared.
     * @param  SettingChecks  $checks  What each value must be beyond its type.
     * @param  Keyring  $keyring  Encrypts and decrypts the secrets.
     * @param  NamedLock  $locks  Puts writers of one setting one after another.
     * @param  ConnectionResolverInterface  $connections  The database, whose transaction a write joins.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The request's time limit, which is how long a writer waits.
     */
    public function __construct(
        private SettingDeclarations $declarations,
        private SettingChecks $checks,
        private Keyring $keyring,
        private NamedLock $locks,
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private SettingsReader $settings,
    ) {}

    /**
     * A declared setting by name.
     *
     * @param  string  $name  The name, as a path gave it.
     */
    public function declared(string $name): ?SettingDeclaration
    {
        return $this->declarations->find($name);
    }

    /**
     * One setting as stored now.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     *
     * @throws \RuntimeException When its stored secret does not decrypt, which never matters here: a
     *                           secret's value is not shown.
     */
    public function view(SettingDeclaration $declaration): SettingView
    {
        return $this->viewOf($declaration, Setting::query()->where('name', $declaration->name)->first());
    }

    /**
     * One setting as stored now, read under the locks a writer of it takes, in their order, held until the
     * caller's transaction ends: what a write's `If-Match` is compared with (docs/design.md API-26).
     *
     * @param  SettingDeclaration  $declaration  The setting.
     *
     * @throws \RuntimeException When a lock is held past its wait, or its stored secret does not decrypt.
     */
    public function viewToWrite(SettingDeclaration $declaration): SettingView
    {
        $this->lockFirst($declaration->name);

        return $this->viewOf($declaration, $this->lockedRow($declaration));
    }

    /**
     * One page of every declared setting, or of those of some keys, in name order.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<string>  $keys  Only the settings of these keys; null for every one. A key no part declares names none.
     * @return Page<SettingView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?array $keys = null): Page|Refusal
    {
        $declarations = $this->listed();
        if ($keys !== null) {
            $declarations = array_intersect_key($declarations, array_flip($keys));
        }
        $sliced = $this->pager->slice(array_map(strval(...), array_keys($declarations)), $page, static fn (string $name): string => $name, boundTo: 'settings');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }
        $rows = Setting::query()->whereIn('name', $sliced->items)->get()->keyBy('name');

        return $sliced->withItems(array_map(fn (string $name): SettingView => $this->viewOf($declarations[$name], $rows->get($name)), $sliced->items));
    }

    /**
     * Where a setting stands in the list of every declared setting, in the list's own name order, as
     * {@see self::page()} pages it: the settings on either side, its place and the total, worked out from the same
     * list by the pager's function for a list held whole. Nothing is read from the table: a neighbor is named
     * by its name alone.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  ?list<string>  $keys  Only the settings of these keys, as the list's filter keeps them; null for every one.
     * @return Neighbors<SettingDeclaration>
     */
    public function neighbors(SettingDeclaration $declaration, ?array $keys = null): Neighbors
    {
        $listed = $this->listed();

        return $this->pager->heldNeighbors(array_values($keys === null ? $listed : array_intersect_key($listed, array_flip($keys))), $declaration->name, static fn (SettingDeclaration $one): string => $one->name);
    }

    /**
     * Every declared setting, in the list's order: by name.
     *
     * @return array<string, SettingDeclaration> By name.
     */
    private function listed(): array
    {
        $declarations = $this->declarations->all();
        ksort($declarations, SORT_STRING);

        return $declarations;
    }

    /**
     * Of some settings, those that have a value stored now, whatever it is: a value set equal to the
     * default is stored. One statement, of the names alone.
     *
     * @param  list<string>  $names  The settings' names.
     * @return list<string> The names that have a value stored, in the order given.
     */
    public function storedOf(array $names): array
    {
        if ($names === []) {
            return [];
        }
        $stored = array_flip(array_map('strval', Setting::query()->whereIn('name', $names)->pluck('name')->all()));

        return array_values(array_filter($names, static fn (string $name): bool => isset($stored[$name])));
    }

    /**
     * Replace a setting's value. The caller is inside a transaction, with its actor set.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  string|int|float|bool|array<array-key, mixed>|\stdClass|null  $value  The new value, as sent: a JSON tree, an object as a `\stdClass` ({@see SettingValues::tree()}), so an empty object or one keyed by numbers is stored as the object it is.
     * @param  bool  $keepSecret  Whether the writer asks for it to be stored encrypted.
     * @return SettingView|Refusal A refusal with code `invalidArgument` naming `value` when the value is not of the setting's type or its part's check refuses it.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait.
     * @throws \JsonException When a structure holds what JSON cannot write.
     */
    public function set(SettingDeclaration $declaration, string|int|float|bool|array|\stdClass|null $value, bool $keepSecret = false): SettingView|Refusal
    {
        if (! SettingValues::fits($declaration->type, $value)) {
            return $this->notOfType($declaration);
        }
        /** @var string|int|bool|array<array-key, mixed>|\stdClass $value It fits the type. */
        $json = SettingValues::encodeTree(self::keyedAsObject($declaration, $value));
        $this->lockFirst($declaration->name);
        $problem = $this->checks->problem($declaration->name, SettingValues::decode($json));
        if ($problem !== null) {
            return StandardRefusals::invalidArgument(['value' => $problem]);
        }
        $row = $this->lockedRow($declaration);

        return $this->store($declaration, $row, $json, $keepSecret);
    }

    /**
     * Change a structured setting in place: the patch is applied to the value as stored now, read under
     * the lock in the caller's transaction. The caller is inside a transaction, with its actor set.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  \stdClass  $patch  The parts to change, as a JSON tree ({@see SettingValues::tree()}); a part set to null is removed.
     * @return SettingView|Refusal A refusal with code `notStructured` for a setting that is not structured,
     *                             or `invalidArgument` naming `patch` when the part's check refuses the result.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait, or its stored secret
     *                           does not decrypt.
     * @throws \JsonException When a structure holds what JSON cannot write.
     */
    public function patch(SettingDeclaration $declaration, \stdClass $patch): SettingView|Refusal
    {
        $patched = $this->patchAsStored($declaration, static fn (): \stdClass => $patch);

        return $patched ?? throw new \LogicException('A patch that is given is always applied.');
    }

    /**
     * Change a structured setting in place by what it holds now: the change is worked out from the value
     * as stored now, read under the lock in the caller's transaction and decrypted where it is a secret,
     * so whether and how to change it is never decided from a value read before, nor from a process's
     * snapshot (R244). The lock its part says a writer takes before the check is taken first, as
     * {@see set()} and {@see unset()} take it. The caller is inside a transaction, with its actor set.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  \Closure(string|int|bool|array<array-key, mixed>|\stdClass): ?\stdClass  $changeOf  Given the value as stored now, or its default where none is, as a JSON tree (a setting kept by key always an object), the patch to apply, as {@see patch()} takes one; null to write nothing.
     * @return SettingView|Refusal|null Null where the change was none and nothing is written; otherwise as
     *                                  {@see patch()} answers.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait, or its stored secret
     *                           does not decrypt.
     * @throws \JsonException When a structure holds what JSON cannot write.
     */
    public function patchAsStored(SettingDeclaration $declaration, \Closure $changeOf): SettingView|Refusal|null
    {
        if ($declaration->type !== SettingType::Structured) {
            return new Refusal(
                RefusalCode::NotStructured,
                'This setting is a single value, so it is replaced, not changed in part.',
                'changeSetting changes a structured setting only; setSetting replaces any setting.',
            );
        }
        // The lock its check is held against comes first, then the setting's own, as every writer takes them.
        $this->lockFirst($declaration->name);
        $row = $this->lockedRow($declaration);
        // Merged as JSON trees, objects kept apart from lists, so an object keyed by numbers stays one.
        $current = $row === null ? SettingValues::encodeDefault($declaration) : $this->storedJson($row);
        $patch = $changeOf(self::keyedAsObject($declaration, SettingValues::answer($current)));
        if ($patch === null) {
            return null;
        }
        $json = SettingValues::encodeTree(MergePatch::apply(SettingValues::tree($current), $patch));
        $problem = $this->checks->problem($declaration->name, SettingValues::decode($json));
        if ($problem !== null) {
            return StandardRefusals::invalidArgument(['patch' => $problem]);
        }

        return $this->store($declaration, $row, $json, false);
    }

    /**
     * A setting's value as stored now, or its default where none is, decrypted where it is a secret, as a
     * JSON tree (a setting kept by key always an object): for a part's own decision about it, read from
     * the table and not from the process's snapshot. Never for an answer, since a secret's value is in it.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @return string|int|bool|array<array-key, mixed>|\stdClass
     *
     * @throws \RuntimeException When its stored secret does not decrypt with the keys this process holds.
     */
    public function storedValue(SettingDeclaration $declaration): string|int|bool|array|\stdClass
    {
        $row = Setting::query()->where('name', $declaration->name)->first();

        return self::keyedAsObject($declaration, SettingValues::answer($row === null ? SettingValues::encodeDefault($declaration) : $this->storedJson($row)));
    }

    /**
     * Put a setting back to its default (docs/design.md OPS-16, R133): its stored value is removed through
     * the audit path, read under the lock in the caller's transaction, so it then reads its declared
     * default and is a secret only where its declaration makes it one. The default is held to the
     * setting's check first, under the same lock, as {@see set()} holds a value sent, and refused with the
     * same words. A setting kept by key is never removed whole ({@see refusalToReplace()}). The caller is
     * inside a transaction, with its actor set.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @return bool|Refusal Whether a stored value was removed, false when none was stored and nothing is
     *                      written; a refusal with code `keyedSetting` for a setting kept by key, or
     *                      `invalidArgument` naming `value` for a default its check refuses now.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait.
     */
    public function unset(SettingDeclaration $declaration): bool|Refusal
    {
        $refused = $this->refusalToReplace($declaration);
        if ($refused !== null) {
            return $refused;
        }
        $this->lockFirst($declaration->name);
        $row = $this->lockedRow($declaration);
        if ($row === null) {
            return false;
        }
        // The default it goes back to is held to the setting's check as a value sent is, so a pair of
        // settings checked against each other is never left in a state that setting it would refuse.
        $problem = $this->checks->problem($declaration->name, SettingValues::decode(SettingValues::encodeDefault($declaration)));
        if ($problem !== null) {
            return StandardRefusals::invalidArgument(['value' => $problem]);
        }
        $row->delete();

        return true;
    }

    /**
     * Whether a setting may be replaced or removed whole (R244, R291): one kept by key, one entry at a
     * time, never is, since a value read before another admin's change would take that change back, and
     * removing it would leave it empty between two steps. It is changed in place with {@see patch()}.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @return ?Refusal A refusal with code `keyedSetting` for a setting kept by key; null for any other.
     */
    public function refusalToReplace(SettingDeclaration $declaration): ?Refusal
    {
        if (! $declaration->keyed) {
            return null;
        }

        return new Refusal(
            RefusalCode::KeyedSetting,
            'This setting is changed one entry at a time, so that no change made meanwhile is taken back; it is never replaced or removed whole.',
            'A setting kept by key is changed in place with changeSetting; setSetting and clearSetting refuse it.',
        );
    }

    /**
     * The stored secrets made under keys other than the current ones (SEC-64).
     *
     * @return list<Setting>
     */
    public function secretsUnderOldKeys(): array
    {
        $found = [];
        foreach (Setting::query()->whereNotNull('encrypted_value')->orderBy('name')->get() as $row) {
            if ($this->keyring->needsReencryption(SettingValues::purpose(), (string) $row->encrypted_value)) {
                $found[] = $row;
            }
        }

        return $found;
    }

    /**
     * Encrypt one stored secret again under the current keys, read fresh under the lock. The caller is
     * inside a transaction, with its actor set.
     *
     * @param  string  $name  The setting's name.
     * @return bool Whether it was encrypted again; false when it is gone or already under the current keys.
     *
     * @throws \RuntimeException When another writer holds it past the wait, or it does not decrypt with the
     *                           keys this process holds.
     */
    public function reencrypt(string $name): bool
    {
        $this->lock($name);
        $row = Setting::query()->where('name', $name)->lockForUpdate()->first();
        if ($row === null || $row->encrypted_value === null || ! $this->keyring->needsReencryption(SettingValues::purpose(), $row->encrypted_value)) {
            return false;
        }
        $row->encrypted_value = $this->keyring->encrypt(SettingValues::purpose(), $this->keyring->decrypt(SettingValues::purpose(), $row->encrypted_value));
        $row->save();

        return true;
    }

    /**
     * The refusal of a value that is not of the setting's declared type.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     */
    private function notOfType(SettingDeclaration $declaration): Refusal
    {
        return StandardRefusals::invalidArgument(['value' => match ($declaration->type) {
            SettingType::Text => 'This setting is text.',
            SettingType::Integer => 'This setting is a whole number.',
            SettingType::Boolean => 'This setting is true or false.',
            SettingType::Structured => 'This setting is a structure: an object or a list.',
        }]);
    }

    /**
     * Take the setting's lock and read its row fresh, locked for the rest of the transaction.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @return ?Setting Null when no value has been stored.
     *
     * @throws \RuntimeException When another writer holds it past the wait.
     */
    private function lockedRow(SettingDeclaration $declaration): ?Setting
    {
        $this->lock($declaration->name);

        return Setting::query()->where('name', $declaration->name)->lockForUpdate()->first();
    }

    /**
     * Take the lock of one setting until the caller's transaction ends. Two admins saving one setting is
     * expected, and the one who holds it holds it for one short transaction, so the other waits as long as
     * a request may run: a request is stopped by its own time limit before the wait ends.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \RuntimeException When another writer holds it past the wait, which only a writer stuck for
     *                           longer than a request may run makes.
     * @throws \LogicException When no transaction is open.
     */
    private function lock(string $name): void
    {
        $wait = (float) max(1, $this->settings->integer(LimitRequestTime::SETTING));
        if (! $this->locks->acquireForTransaction('setting.'.$name, $wait, $this->connections->connection())) {
            throw new \RuntimeException("Another change to the setting {$name} did not finish in time.");
        }
    }

    /**
     * Take the lock its part says a writer of the setting takes before the value is checked
     * ({@see SettingChecks::lockFirst()}), until the caller's transaction ends; none for most settings.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \RuntimeException When another holds it past the wait.
     * @throws \LogicException When no transaction is open.
     */
    private function lockFirst(string $name): void
    {
        $lock = $this->checks->firstLockOf($name);
        if ($lock === null) {
            return;
        }
        $wait = (float) max(1, $this->settings->integer(LimitRequestTime::SETTING));
        if (! $this->locks->acquireForTransaction($lock, $wait, $this->connections->connection())) {
            throw new \RuntimeException("Another change that the setting {$name} is checked against did not finish in time.");
        }
    }

    /**
     * Write a value through the audit path, encrypted where it must be.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  ?Setting  $row  Its row, read under the lock; null to make one.
     * @param  string  $json  A value that passed its checks, as JSON text.
     * @param  bool  $keepSecret  Whether the writer asks for it to be stored encrypted.
     */
    private function store(SettingDeclaration $declaration, ?Setting $row, string $json, bool $keepSecret): SettingView
    {
        $row ??= new Setting(['name' => $declaration->name]);
        if ($declaration->secret || $keepSecret || $row->isEncrypted()) {
            $row->value = null;
            $row->encrypted_value = $this->keyring->encrypt(SettingValues::purpose(), $json);
        } else {
            $row->value = $json;
            $row->encrypted_value = null;
        }
        $row->save();

        return $this->viewOf($declaration, $row);
    }

    /**
     * A row's value as JSON text, decrypted where it is a secret.
     *
     * @param  Setting  $row  The row.
     *
     * @throws \RuntimeException When a secret does not decrypt with the keys this process holds.
     */
    private function storedJson(Setting $row): string
    {
        return $row->encrypted_value !== null
            ? $this->keyring->decrypt(SettingValues::purpose(), $row->encrypted_value)
            : (string) $row->value;
    }

    /**
     * A value of a setting kept by key as the object it always is (R291): one sent or stored as a list,
     * which can only be empty, since its check refuses any other, is that object with nobody in it. So
     * a keyed setting is written and answered as `{}` and never `[]`, the empty list stored before the
     * setting was kept by key included. Any other setting's value is as it is.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  string|int|bool|array<array-key, mixed>|\stdClass  $value  The value, as a JSON tree.
     * @return string|int|bool|array<array-key, mixed>|\stdClass
     */
    private static function keyedAsObject(SettingDeclaration $declaration, string|int|bool|array|\stdClass $value): string|int|bool|array|\stdClass
    {
        return $declaration->keyed && is_array($value) ? (object) $value : $value;
    }

    /**
     * A setting as an admin is shown it: its value and its declared default as JSON trees, objects kept
     * apart from lists, and no value of a secret and no default of a declared secret.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  ?Setting  $row  Its stored row, if it has one.
     *
     * @throws \UnexpectedValueException When the stored text is not a setting's value.
     * @throws \JsonException When a declared default holds what JSON cannot write.
     */
    private function viewOf(SettingDeclaration $declaration, ?Setting $row): SettingView
    {
        $secret = $declaration->secret || ($row?->isEncrypted() ?? false);
        $default = $declaration->secret ? null : SettingValues::answer(SettingValues::encodeDefault($declaration));
        $value = match (true) {
            $secret => null,
            $row === null => $default,
            default => self::keyedAsObject($declaration, SettingValues::answer($this->storedJson($row))),
        };

        return new SettingView($declaration, $this->declarations->groupOf($declaration->name), $secret, $row !== null, $value, $row?->updated_at?->toDateTimeImmutable(), $default);
    }
}
