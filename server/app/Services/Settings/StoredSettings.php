<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Contracts\SettingsReader;
use App\Enums\SettingType;
use App\Models\Settings\Setting;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingValues;
use Illuminate\Database\QueryException;

/**
 * The settings reader (docs/design.md OPS-16): every declared setting, with the value stored for it or,
 * where none is, its declared default. A secret comes back decrypted.
 *
 * A process reads the table once, at the first setting it asks for, and keeps that snapshot for the rest
 * of its life, or, in a worker, for the rest of the job: a value changed since reaches a request when it
 * next starts and a worker when its next job starts, so code never sees a setting change under it part
 * way through, and a worker never runs on a value older than its job. That is why a shared structured
 * setting is never read, changed and written back from a snapshot ({@see SettingsStore::patch()}). A
 * long-running process told that settings changed reads them again with {@see refresh()}, as a worker
 * does at the start of each job; a check that must see the value last committed reads it past the
 * snapshot ({@see storedText()}). While the table's migration is pending every setting reads its
 * default, so the server still starts: whether the table is there is asked of the catalogue, never by a
 * read that fails, so a caller's transaction is never aborted by it, and the answer is kept as the
 * snapshot is.
 *
 * Each getter answers only for a setting declared with its own type, as the declared-defaults reader does.
 * A stored value of another type than the declaration's, which only a changed declaration can leave,
 * is a part's bug and throws, never a silent fallback to the default.
 */
final class StoredSettings implements SettingsReader
{
    /** @var ?array<string, array{plain: ?string, secret: ?string}> The stored rows by name; null until read. */
    private ?array $stored = null;

    /** @var array<string, string|int|bool|array<array-key, mixed>> The stored values decoded so far, by name. */
    private array $decoded = [];

    /**
     * @param  SettingDeclarations  $declarations  What the parts declared.
     * @param  Keyring  $keyring  Decrypts the secrets.
     */
    public function __construct(
        private readonly SettingDeclarations $declarations,
        private readonly Keyring $keyring,
    ) {}

    /**
     * Whether a setting is declared.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function has(string $name): bool
    {
        return $this->declarations->find($name) !== null;
    }

    /**
     * A text setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as text, or its stored value is not text.
     */
    #[\Override]
    public function text(string $name): string
    {
        $value = $this->valueOf($name, SettingType::Text);
        if (! is_string($value)) {
            throw new \LogicException("The setting {$name} is not text.");
        }

        return $value;
    }

    /**
     * A whole-number setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as a whole number, or its stored value is not one.
     */
    #[\Override]
    public function integer(string $name): int
    {
        $value = $this->valueOf($name, SettingType::Integer);
        if (! is_int($value)) {
            throw new \LogicException("The setting {$name} is not a whole number.");
        }

        return $value;
    }

    /**
     * A yes-or-no setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as yes or no, or its stored value is not one.
     */
    #[\Override]
    public function boolean(string $name): bool
    {
        $value = $this->valueOf($name, SettingType::Boolean);
        if (! is_bool($value)) {
            throw new \LogicException("The setting {$name} is not yes or no.");
        }

        return $value;
    }

    /**
     * A structured setting.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed>
     *
     * @throws \LogicException When it is not declared as structured, or its stored value is not a structure.
     */
    #[\Override]
    public function structured(string $name): array
    {
        $value = $this->valueOf($name, SettingType::Structured);
        if (! is_array($value)) {
            throw new \LogicException("The setting {$name} is not structured.");
        }

        return $value;
    }

    /**
     * A text setting as stored now, read from its row past the snapshot, which stays as it was.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as text, or its stored value is not text.
     * @throws \RuntimeException When a stored secret does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function storedText(string $name): string
    {
        $value = $this->storedValue($name, SettingType::Text);
        if (! is_string($value)) {
            throw new \LogicException("The setting {$name} is not text.");
        }

        return $value;
    }

    /**
     * A whole-number setting as stored now, read from its row past the snapshot, which stays as it was.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as a whole number, or its stored value is not one.
     * @throws \RuntimeException When a stored secret does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function storedInteger(string $name): int
    {
        $value = $this->storedValue($name, SettingType::Integer);
        if (! is_int($value)) {
            throw new \LogicException("The setting {$name} is not a whole number.");
        }

        return $value;
    }

    /**
     * A structured setting as stored now, read from its row past the snapshot, which stays as it was.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed>
     *
     * @throws \LogicException When it is not declared as structured, or its stored value is not a structure.
     * @throws \RuntimeException When a stored secret does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function storedStructured(string $name): array
    {
        $value = $this->storedValue($name, SettingType::Structured);
        if (! is_array($value)) {
            throw new \LogicException("The setting {$name} is not structured.");
        }

        return $value;
    }

    /**
     * A setting's value as stored now, read from its row past the snapshot; its default where no row is,
     * or while the table's migration is pending.
     *
     * @param  string  $name  The setting's name.
     * @param  SettingType  $type  The type it is declared with.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \LogicException When it is not declared with the type.
     * @throws \RuntimeException When a stored secret does not decrypt with the keys this process holds.
     */
    private function storedValue(string $name, SettingType $type): string|int|bool|array
    {
        $declaration = $this->declaredAs($name, $type);
        $model = new Setting;
        $row = $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())
            ? Setting::query()->where('name', $name)->first(['value', 'encrypted_value'])
            : null;

        return $row === null ? $declaration->default : $this->decodedRow($name, $type, ['plain' => $row->value, 'secret' => $row->encrypted_value]);
    }

    /**
     * Forget the snapshot, so the next setting asked for reads the table again. A worker does so as each
     * job begins, so a job reads the settings as they are when it starts and keeps them to its end.
     */
    public function refresh(): void
    {
        $this->stored = null;
        $this->decoded = [];
    }

    /**
     * The value in force of a setting declared with the given type.
     *
     * @param  string  $name  The setting's name.
     * @param  SettingType  $type  The type the getter reads.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \LogicException When it is not declared, or declared with another type.
     * @throws \RuntimeException When a stored secret does not decrypt with the keys this process holds.
     */
    private function valueOf(string $name, SettingType $type): string|int|bool|array
    {
        $declaration = $this->declaredAs($name, $type);
        if (array_key_exists($name, $this->decoded)) {
            return $this->decoded[$name];
        }
        $row = $this->snapshot()[$name] ?? null;
        if ($row === null) {
            return $declaration->default;
        }

        return $this->decoded[$name] = $this->decodedRow($name, $type, $row);
    }

    /**
     * A setting's declaration, which must be of the type the getter reads.
     *
     * @param  string  $name  The setting's name.
     * @param  SettingType  $type  The type the getter reads.
     *
     * @throws \LogicException When it is not declared, or declared with another type.
     */
    private function declaredAs(string $name, SettingType $type): SettingDeclaration
    {
        $declaration = $this->declarations->find($name);
        if ($declaration === null) {
            throw new \LogicException("The setting {$name} is not declared.");
        }
        if ($declaration->type !== $type) {
            throw new \LogicException("The setting {$name} is declared as {$declaration->type->value}, not {$type->value}.");
        }

        return $declaration;
    }

    /**
     * The value a stored row holds, decrypted where it is a secret.
     *
     * @param  string  $name  The setting's name.
     * @param  SettingType  $type  Its declared type.
     * @param  array{plain: ?string, secret: ?string}  $row  The row.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \LogicException When the stored text cannot be read, or is not of the declared type.
     * @throws \RuntimeException When a stored secret does not decrypt with the keys this process holds.
     */
    private function decodedRow(string $name, SettingType $type, array $row): string|int|bool|array
    {
        $json = $row['secret'] !== null ? $this->keyring->decrypt(SettingValues::purpose(), $row['secret']) : (string) $row['plain'];
        try {
            $value = SettingValues::decode($json);
        } catch (\UnexpectedValueException $exception) {
            throw new \LogicException("The stored setting {$name} cannot be read.", 0, $exception);
        }
        if (! SettingValues::fits($type, $value)) {
            throw new \LogicException("The stored setting {$name} is not {$type->value}, as it is declared.");
        }

        return $value;
    }

    /**
     * The stored rows, read once.
     *
     * @return array<string, array{plain: ?string, secret: ?string}>
     *
     * @throws QueryException When the table cannot be read.
     */
    private function snapshot(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }
        // Asked of the catalogue, which cannot fail for a missing table: a failed SELECT inside the
        // caller's transaction would abort it on PostgreSQL. The answer is kept like any snapshot.
        $model = new Setting;
        if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return $this->stored = [];
        }
        $rows = Setting::query()->get(['name', 'value', 'encrypted_value']);
        $stored = [];
        foreach ($rows as $row) {
            $stored[$row->name] = ['plain' => $row->value, 'secret' => $row->encrypted_value];
        }

        return $this->stored = $stored;
    }
}
