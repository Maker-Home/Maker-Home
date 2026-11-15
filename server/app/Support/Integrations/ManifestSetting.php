<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\Integrations\PluginSettingType;

/**
 * One setting a plugin's manifest declares (docs/design.md INT-6). One marked as needed must be set
 * before the plugin is put in use.
 */
final readonly class ManifestSetting
{
    /**
     * @param  string  $key  Its key, lowerCamelCase.
     * @param  PluginSettingType  $type  Its type.
     * @param  bool  $secret  Whether it is a secret: stored encrypted and never shown again after entry.
     * @param  string  $description  What it is, for the admin screen.
     * @param  bool  $needed  Whether the plugin cannot be put in use while it is unset.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public bool $secret,
        public string $description,
        public bool $needed = false,
    ) {}
}
