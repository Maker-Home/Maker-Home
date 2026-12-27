<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginField;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Integrations\PluginSettingType;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;

/**
 * One field of a form on a plugin's page (INT-6), declared as a setting is, so a screen draws it by its
 * type as it draws a setting. A secret is drawn as a password field and never drawn back.
 */
#[Example(['key' => 'invoiceId', 'type' => 'text', 'label' => 'Invoice', 'description' => 'The invoice at the company.', 'needed' => true, 'secret' => false, 'choices' => [], 'value' => null, 'choice' => null])]
final readonly class PluginFormField
{
    /**
     * @param  string  $key  Its key, by which its value is sent.
     * @param  PluginSettingType  $type  Its type: what a value sent for it must be. Never `choiceMap`.
     * @param  string  $label  Its label.
     * @param  ?string  $description  What it is for; null for nothing more than the label.
     * @param  bool  $needed  Whether a value must be sent.
     * @param  bool  $secret  Whether it is a secret.
     * @param  list<PluginSettingChoice>  $choices  For a field of type `choice`, what it may be; empty otherwise.
     * @param  string|int|float|bool|null  $value  What is drawn in it to start; null for nothing, for a choice and always for a secret.
     * @param  ?PluginSettingChoice  $choice  For a field of type `choice`, what is drawn picked to start; null otherwise or for none.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public string $label,
        public ?string $description,
        public bool $needed,
        public bool $secret,
        #[AtMost(PluginField::MOST_CHOICES)] public array $choices,
        public string|int|float|bool|null $value,
        public ?PluginSettingChoice $choice,
    ) {}

    /** The answer for a field. */
    public static function of(PluginField $field): self
    {
        $value = $field->secret || $field->value instanceof SettingChoice ? null : $field->value;
        $choice = $field->value instanceof SettingChoice ? PluginSettingChoice::of($field->value) : null;

        return new self($field->key, $field->type, $field->label, $field->description, $field->needed, $field->secret, array_map(PluginSettingChoice::of(...), $field->choices), $value, $choice);
    }
}
