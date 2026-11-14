<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Enums\SettingType;
use App\Support\Secrets\KeyPurpose;
use App\Support\SettingDeclaration;

/**
 * How a setting's value is kept (docs/design.md OPS-16, SEC-4, SEC-64): as JSON text, and for a secret
 * that text encrypted through the keyring under the purpose `settings`. Raising the purpose's version
 * here, or replacing the master key, leaves every stored secret readable under the keys that made it
 * until `mh oneoff reencrypt-secrets` encrypts it again under the current ones.
 */
final class SettingValues
{
    /** The name of the derived key the secret settings are encrypted under. */
    public const string PURPOSE_NAME = 'settings';

    /** The version of that key new values are encrypted under. */
    public const int PURPOSE_VERSION = 1;

    /** How a value is written as JSON text. */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * The key purpose of the secret settings.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, self::PURPOSE_VERSION);
    }

    /**
     * A value as JSON text.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     *
     * @throws \JsonException When a structure holds something JSON cannot write.
     */
    public static function encode(string|int|bool|array $value): string
    {
        return json_encode($value, self::JSON_FLAGS);
    }

    /**
     * A setting's declared default as JSON text: an object for a setting declared keyed, though it has
     * no keys, and otherwise as {@see encode()} writes it.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     *
     * @throws \JsonException When the default holds something JSON cannot write.
     */
    public static function encodeDefault(SettingDeclaration $declaration): string
    {
        return $declaration->keyed && is_array($declaration->default)
            ? json_encode((object) $declaration->default, self::JSON_FLAGS)
            : self::encode($declaration->default);
    }

    /**
     * A value from its JSON text.
     *
     * @param  string  $json  The stored text.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \UnexpectedValueException When the text is not a value a setting holds.
     */
    public static function decode(string $json): string|int|bool|array
    {
        try {
            $value = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('A stored setting is not JSON.', 0, $exception);
        }
        if (! is_string($value) && ! is_int($value) && ! is_bool($value) && ! is_array($value)) {
            throw new \UnexpectedValueException('A stored setting holds a '.get_debug_type($value).', which no setting is.');
        }

        return $value;
    }

    /**
     * A value from its JSON text with objects kept apart from lists: an object is a `\stdClass`, so one
     * keyed by numbers, or an empty one, is still an object. What {@see MergePatch} works on.
     *
     * @param  string  $json  The text.
     * @return scalar|array<array-key, mixed>|\stdClass|null
     *
     * @throws \JsonException When the text is not JSON.
     */
    public static function tree(string $json): mixed
    {
        return json_decode($json, false, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * A value from its JSON text as an answer gives it: with objects kept apart from lists, so an empty
     * object or one keyed by numbers is answered as the object it is (OPS-16).
     *
     * @param  string  $json  The stored text.
     * @return string|int|bool|array<array-key, mixed>|\stdClass
     *
     * @throws \UnexpectedValueException When the text is not a value a setting holds.
     */
    public static function answer(string $json): string|int|bool|array|\stdClass
    {
        try {
            $value = self::tree($json);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('A stored setting is not JSON.', 0, $exception);
        }
        if (! is_string($value) && ! is_int($value) && ! is_bool($value) && ! is_array($value) && ! $value instanceof \stdClass) {
            throw new \UnexpectedValueException('A stored setting holds a '.get_debug_type($value).', which no setting is.');
        }

        return $value;
    }

    /**
     * A JSON tree as JSON text, written as {@see encode()} writes a value.
     *
     * @param  scalar|array<array-key, mixed>|\stdClass|null  $tree  The tree, objects as `\stdClass`.
     *
     * @throws \JsonException When it holds something JSON cannot write.
     */
    public static function encodeTree(mixed $tree): string
    {
        return json_encode($tree, self::JSON_FLAGS);
    }

    /**
     * Whether a value is of a setting's declared type.
     *
     * @param  SettingType  $type  The declared type.
     * @param  string|int|float|bool|array<array-key, mixed>|\stdClass|null  $value  The value, as a caller sent it; an object as a `\stdClass` or an array.
     */
    public static function fits(SettingType $type, string|int|float|bool|array|\stdClass|null $value): bool
    {
        return match ($type) {
            SettingType::Text => is_string($value),
            SettingType::Integer => is_int($value),
            SettingType::Boolean => is_bool($value),
            SettingType::Structured => is_array($value) || $value instanceof \stdClass,
        };
    }
}
