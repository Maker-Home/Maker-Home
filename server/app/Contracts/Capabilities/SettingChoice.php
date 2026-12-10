<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One thing a setting may be picked as (docs/design.md INT-17): the outside system's own id for it and
 * the name it shows, such as an account of the books. A pick is kept as both, so a page shows the name
 * without asking the outside system again.
 */
final readonly class SettingChoice
{
    /** The most characters an id or a name has. */
    public const int MAX_LENGTH = 200;

    /**
     * @param  string  $id  The outside system's id for it.
     * @param  string  $name  The name it shows.
     *
     * @throws PluginNonsense When the id is empty or either is too long.
     */
    public function __construct(
        public string $id,
        public string $name,
    ) {
        if (trim($id) === '' || mb_strlen($id) > self::MAX_LENGTH || mb_strlen($name) > self::MAX_LENGTH) {
            throw new PluginNonsense('A choice has an id and a name of at most '.self::MAX_LENGTH.' characters, and its id is not empty.');
        }
    }

    /**
     * A pick as it is kept, or null where the value is not one.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The kept value: `{id, name}`.
     */
    public static function fromKept(mixed $value): ?self
    {
        if (! is_array($value) || ! is_string($value['id'] ?? null) || ! is_string($value['name'] ?? null)) {
            return null;
        }
        try {
            return new self($value['id'], $value['name']);
        } catch (PluginNonsense) {
            return null;
        }
    }

    /**
     * As it is kept.
     *
     * @return array{id: string, name: string}
     */
    public function kept(): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }
}
