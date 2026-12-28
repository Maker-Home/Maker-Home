<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Integrations\PluginSettingType;
use App\Support\Contract\Example;
use App\Support\Integrations\ManifestSetting;
use App\Support\Integrations\PluginSettingView;

/**
 * One setting a plugin's manifest declares, as the API gives it (INT-6): its type and
 * what it is, as the manifest says, so a screen can draw the field from them; a secret's value is always
 * null.
 */
#[Example(['key' => 'fromName', 'type' => 'text', 'description' => 'The name receipts are sent from.', 'secret' => false, 'hasValue' => true, 'value' => 'Sample Workshop', 'default' => null, 'changeable' => true, 'list' => null])]
final readonly class PluginSetting
{
    /**
     * @param  string  $key  Its key.
     * @param  PluginSettingType  $type  Its type: what a value sent for it must be.
     * @param  string  $description  What it is, as the manifest describes it, for the screen.
     * @param  bool  $secret  Whether it is a secret.
     * @param  bool  $hasValue  Whether it has a value.
     * @param  string|int|float|bool|null  $value  Its value; always null for a secret, which is never shown again, and for a pick or a map of picks.
     * @param  string|int|float|bool|null  $default  The value it has where nothing is saved, as the manifest declares it; null for none. A screen shows it as the field's placeholder.
     * @param  bool  $changeable  Whether it may be changed on this site; false for the setting of a plugin's dev mode on a development site, which keeps it on. A screen does not offer it.
     * @param  ?string  $list  For a choice (INT-17), the plugin's list it is picked from, as `listPluginSettingChoices` takes it; null otherwise.
     * @param  ?PluginSettingChoice  $choice  For a choice, what it is picked as; null otherwise or while unset.
     * @param  list<PluginSettingField>  $fields  For a map of picks, what each entry holds; empty otherwise.
     * @param  list<PluginSettingEntry>  $entries  For a map of picks, each entry of the core's list it is keyed by, with what is set; empty otherwise.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public string $description,
        public bool $secret,
        public bool $hasValue,
        public string|int|float|bool|null $value,
        public string|int|float|bool|null $default,
        public bool $changeable,
        public ?string $list = null,
        public ?PluginSettingChoice $choice = null,
        public array $fields = [],
        public array $entries = [],
    ) {}

    /**
     * The answer for a setting.
     *
     * @param  PluginSettingView  $view  The setting as an admin may see it.
     * @param  ?ManifestSetting  $declared  The setting as its manifest declares it; null for a plain one.
     * @param  array<string, string>  $entryNames  For a map of picks, the entries of the core's list, each name by its key.
     */
    public static function of(PluginSettingView $view, ?ManifestSetting $declared = null, array $entryNames = []): self
    {
        $plain = is_array($view->value) ? null : $view->value;
        if ($declared === null || ! $declared->type->picks()) {
            return new self($view->key, $view->type, $view->description, $view->secret, $view->hasValue, $view->secret ? null : $plain, $declared?->default, $view->changeable);
        }
        $kept = is_array($view->value) ? $view->value : [];
        if ($declared->type === PluginSettingType::Choice) {
            $choice = SettingChoice::fromKept($kept);

            return new self($view->key, $view->type, $view->description, false, $view->hasValue, null, null, $view->changeable, $declared->list, $choice === null ? null : PluginSettingChoice::of($choice));
        }
        $entries = [];
        foreach ($entryNames + array_fill_keys(array_map(strval(...), array_keys($kept)), '') as $key => $name) {
            $picks = [];
            $set = $kept[$key] ?? [];
            foreach ($declared->fields as $field) {
                $value = is_array($set) ? ($set[$field->key] ?? null) : null;
                $choice = SettingChoice::fromKept($value);
                if (is_bool($value) || $choice !== null) {
                    $picks[] = new PluginSettingPick($field->key, $choice === null ? null : PluginSettingChoice::of($choice), is_bool($value) ? $value : null);
                }
            }
            $entries[] = new PluginSettingEntry((string) $key, $name === '' ? (string) $key : $name, $picks);
        }

        return new self($view->key, $view->type, $view->description, false, $view->hasValue, null, null, $view->changeable, null, null, array_map(PluginSettingField::of(...), $declared->fields), $entries);
    }
}
