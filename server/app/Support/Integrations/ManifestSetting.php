<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\Integrations\ChoiceMapEntries;
use App\Enums\Integrations\PluginSettingType;

/**
 * One setting a plugin's manifest declares (INT-6, INT-17). One marked as needed must be set
 * before the plugin is put in use. A setting of type `choice` names the plugin's list it is picked from; one
 * of type `choiceMap` names the core's list it is keyed by and the fields each entry holds, each itself a
 * `choice` or a `boolean`. A plain setting that is not a secret may declare a default, which the core hands the
 * plugin where nothing is saved and a screen shows as the field's placeholder.
 */
final readonly class ManifestSetting
{
    /**
     * @param  string  $key  Its key, lowerCamelCase.
     * @param  PluginSettingType  $type  Its type.
     * @param  bool  $secret  Whether it is a secret: stored encrypted and never shown again after entry.
     * @param  string  $description  What it is, for the admin screen.
     * @param  bool  $needed  Whether the plugin cannot be put in use while it is unset.
     * @param  ?string  $list  For a choice, the plugin's own name of the list it is picked from; null otherwise.
     * @param  ?ChoiceMapEntries  $entries  For a choice map, the core's list it is keyed by; null otherwise.
     * @param  list<ManifestSetting>  $fields  For a choice map, what each entry holds; empty otherwise.
     * @param  string|int|float|bool|null  $default  The value it has where nothing is saved, of its type; null for none.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public bool $secret,
        public string $description,
        public bool $needed = false,
        public ?string $list = null,
        public ?ChoiceMapEntries $entries = null,
        public array $fields = [],
        public string|int|float|bool|null $default = null,
    ) {}

    /**
     * The field of a choice map's entry under a key, if it declares one.
     *
     * @param  string  $key  The field's key.
     */
    public function field(string $key): ?self
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }
}
