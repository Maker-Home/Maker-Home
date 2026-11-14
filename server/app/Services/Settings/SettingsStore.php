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
use Illuminate\Pagination\Cursor;

/**
 * The one place a setting is stored, and where an admin reads what is stored now (docs/design.md OPS-9,
 * OPS-16, SEC-4, SEC-64).
 *
 * Every write goes through the audit path ({@see Setting}) in the caller's transaction, under a named
 * lock on the setting, and reads the row fresh inside it, so two writers of one setting go one after
 * the other and neither works from what it read before. A value is checked against its declaration's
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
     * @param  CursorPager  $pager  Seals and opens the list's cursor.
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
     * One page of every declared setting, in name order.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SettingView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        $after = null;
        if ($page->cursor !== null) {
            // A cursor another list sealed opens here too; it names no setting, and is refused, never thrown.
            $after = $this->pager->open($page->cursor)?->toArray()['name'] ?? null;
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $declarations = $this->declarations->all();
        ksort($declarations, SORT_STRING);
        $names = array_values(array_filter(array_keys($declarations), static fn (string $name): bool => $after === null || strcmp($name, $after) > 0));
        $chosen = array_slice($names, 0, $page->limit);
        $rows = Setting::query()->whereIn('name', $chosen)->get()->keyBy('name');
        $views = array_map(fn (string $name): SettingView => $this->viewOf($declarations[$name], $rows->get($name)), $chosen);
        $last = end($chosen);
        $next = count($names) > $page->limit && $last !== false ? $this->pager->seal(new Cursor(['name' => $last])) : null;

        return new Page($views, $next);
    }

    /**
     * Replace a setting's value. The caller is inside a transaction, with its actor set.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The new value, as sent.
     * @param  bool  $keepSecret  Whether the writer asks for it to be stored encrypted.
     * @return SettingView|Refusal A refusal with code `malformed` naming `value` when the value is not of
     *                             the setting's type or its part's check refuses it.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait.
     * @throws \JsonException When a structure holds what JSON cannot write.
     */
    public function set(SettingDeclaration $declaration, string|int|float|bool|array|null $value, bool $keepSecret = false): SettingView|Refusal
    {
        $problem = $this->problemWith($declaration, $value);
        if ($problem !== null) {
            return $problem;
        }
        /** @var string|int|bool|array<array-key, mixed> $value The check has passed. */
        $row = $this->lockedRow($declaration);

        return $this->store($declaration, $row, SettingValues::encode($value), $keepSecret);
    }

    /**
     * Change a structured setting in place: the patch is applied to the value as stored now, read under
     * the lock in the caller's transaction. The caller is inside a transaction, with its actor set.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  \stdClass  $patch  The parts to change, as a JSON tree ({@see SettingValues::tree()}); a part set
     *                            to null is removed.
     * @return SettingView|Refusal A refusal with code `notStructured` for a setting that is not structured,
     *                             or `malformed` naming `patch` when the part's check refuses the result.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait, or its stored secret
     *                           does not decrypt.
     * @throws \JsonException When a structure holds what JSON cannot write.
     */
    public function patch(SettingDeclaration $declaration, \stdClass $patch): SettingView|Refusal
    {
        if ($declaration->type !== SettingType::Structured) {
            return new Refusal(
                RefusalCode::NotStructured,
                'This setting is a single value, so it is replaced, not changed in part.',
                'patchSetting changes a structured setting only; setSetting replaces any setting.',
            );
        }
        $row = $this->lockedRow($declaration);
        // Merged as JSON trees, objects kept apart from lists, so an object keyed by numbers stays one.
        $current = $row === null ? SettingValues::encode($declaration->default) : $this->storedJson($row);
        $json = SettingValues::encodeTree(MergePatch::apply(SettingValues::tree($current), $patch));
        $problem = $this->checks->problem($declaration->name, SettingValues::decode($json));
        if ($problem !== null) {
            return StandardRefusals::malformed(['patch' => $problem]);
        }

        return $this->store($declaration, $row, $json, false);
    }

    /**
     * Put a setting back to its default (docs/design.md OPS-16, R133): its stored value is removed through
     * the audit path, read under the lock in the caller's transaction, so it then reads its declared
     * default and is a secret only where its declaration makes it one. The caller is inside a
     * transaction, with its actor set.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @return bool Whether a stored value was removed; false when none was stored, and nothing is written.
     *
     * @throws \RuntimeException When another writer holds the setting past the wait.
     */
    public function unset(SettingDeclaration $declaration): bool
    {
        $row = $this->lockedRow($declaration);
        if ($row === null) {
            return false;
        }
        $row->delete();

        return true;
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
     * The refusal of a value that may not be stored, if it may not.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value as sent.
     */
    private function problemWith(SettingDeclaration $declaration, string|int|float|bool|array|null $value): ?Refusal
    {
        if (! SettingValues::fits($declaration->type, $value)) {
            return StandardRefusals::malformed(['value' => match ($declaration->type) {
                SettingType::Text => 'This setting is text.',
                SettingType::Integer => 'This setting is a whole number.',
                SettingType::Boolean => 'This setting is true or false.',
                SettingType::Structured => 'This setting is a structure: an object or a list.',
            }]);
        }
        /** @var string|int|bool|array<array-key, mixed> $value It fits the type. */
        $problem = $this->checks->problem($declaration->name, $value);

        return $problem === null ? null : StandardRefusals::malformed(['value' => $problem]);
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
        if (! $this->locks->takeForTransaction('setting.'.$name, $wait, $this->connections->connection())) {
            throw new \RuntimeException("Another change to the setting {$name} did not finish in time.");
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
     * A row's value, decrypted where it is a secret.
     *
     * @param  Setting  $row  The row.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \RuntimeException When a secret does not decrypt with the keys this process holds.
     * @throws \UnexpectedValueException When the stored text is not a setting's value.
     */
    private function storedValue(Setting $row): string|int|bool|array
    {
        return SettingValues::decode($this->storedJson($row));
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
     * A setting as an admin is shown it.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  ?Setting  $row  Its stored row, if it has one.
     *
     * @throws \UnexpectedValueException When the stored text is not a setting's value.
     */
    private function viewOf(SettingDeclaration $declaration, ?Setting $row): SettingView
    {
        $secret = $declaration->secret || ($row?->isEncrypted() ?? false);
        $value = match (true) {
            $secret => null,
            $row === null => $declaration->default,
            default => $this->storedValue($row),
        };

        return new SettingView($declaration, $secret, $row !== null, $value, $row?->updated_at?->toDateTimeImmutable());
    }
}
