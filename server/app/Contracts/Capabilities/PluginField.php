<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginSettingType;

/**
 * One field of a form on a plugin's page (INT-6), declared as a setting is: its key, its type, its label,
 * what it is for, whether it is needed, whether it is a secret, the choices of one of type choice, and what
 * is drawn in it to start. The core checks a value sent for it by its type before the plugin sees it.
 */
final readonly class PluginField
{
    /** The most characters a description has. */
    public const int DESCRIPTION_MAX_LENGTH = 300;

    /** The most choices a field of type choice carries. */
    public const int MOST_CHOICES = 200;

    /** The most characters a value of text has, as sent and as drawn to start. */
    public const int TEXT_MAX_LENGTH = 1000;

    /**
     * @param  string  $key  Its key, unique in its form.
     * @param  PluginSettingType  $type  Its type: any but a choice map.
     * @param  string  $label  Its label, in plain words.
     * @param  ?string  $description  What it is for; null for nothing more than the label.
     * @param  bool  $needed  Whether a value must be sent.
     * @param  bool  $secret  Whether it is a secret, drawn as a password and never drawn back.
     * @param  list<SettingChoice>  $choices  For a field of type choice, what it may be; none for any other.
     * @param  string|int|float|bool|SettingChoice|null  $value  What is drawn in it to start; null for nothing, and always for a secret.
     *
     * @throws PluginNonsense When a limit is broken, or the type, the choices and the value do not agree.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public string $label,
        public ?string $description = null,
        public bool $needed = false,
        public bool $secret = false,
        public array $choices = [],
        public string|int|float|bool|SettingChoice|null $value = null,
    ) {
        PluginPageLimits::requireKey($key, 'field');
        PluginPageLimits::requireWords($label, PluginPageLimits::LABEL_MAX_LENGTH, 'field\'s label');
        PluginPageLimits::requireOptionalWords($description, self::DESCRIPTION_MAX_LENGTH, 'field\'s description');
        if ($type === PluginSettingType::ChoiceMap) {
            throw new PluginNonsense('A field of a form is of any type but a choice map.');
        }
        if (($type === PluginSettingType::Choice) !== ($choices !== []) || count($choices) > self::MOST_CHOICES) {
            throw new PluginNonsense('A field of type choice carries from 1 to '.self::MOST_CHOICES.' choices, and no other field carries any.');
        }
        if ($value !== null && ($secret || ! self::fits($type, $value, $choices))) {
            throw new PluginNonsense('A field is drawn to start with a value of its type, among its choices, and a secret with none.');
        }
    }

    /**
     * Whether a value is one a field of a type takes: of the type, a text of at most its length, and a
     * choice among the field's choices.
     *
     * @param  PluginSettingType  $type  The field's type.
     * @param  string|int|float|bool|SettingChoice  $value  The value.
     * @param  list<SettingChoice>  $choices  The field's choices.
     */
    public static function fits(PluginSettingType $type, string|int|float|bool|SettingChoice $value, array $choices): bool
    {
        if ($value instanceof SettingChoice) {
            return $type === PluginSettingType::Choice && array_any($choices, static fn (SettingChoice $choice): bool => $choice->id === $value->id);
        }
        if (is_string($value) && mb_strlen($value) > self::TEXT_MAX_LENGTH) {
            return false;
        }

        return $type !== PluginSettingType::Choice && $type->accepts($value);
    }
}
