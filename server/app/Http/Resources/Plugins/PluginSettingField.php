<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\PluginSettingType;
use App\Support\Contract\Example;
use App\Support\Integrations\ManifestSetting;

/**
 * One field each entry of a map of picks holds (INT-17), as the manifest declares it.
 */
#[Example(['key' => 'channel', 'type' => 'choice', 'description' => 'The channel it posts to.', 'list' => 'channels'])]
final readonly class PluginSettingField
{
    /**
     * @param  string  $key  Its key.
     * @param  PluginSettingType  $type  `choice` or `boolean`.
     * @param  string  $description  What it is, for the screen.
     * @param  ?string  $list  For a choice, the plugin's list it is picked from, as `listPluginSettingChoices` takes it; null for yes or no.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public string $description,
        public ?string $list,
    ) {}

    /** The answer for a field, as the manifest declares it. */
    public static function of(ManifestSetting $field): self
    {
        return new self($field->key, $field->type, $field->description, $field->list);
    }
}
