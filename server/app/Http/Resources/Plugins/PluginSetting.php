<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\PluginSettingType;
use App\Support\Integrations\PluginSettingView;

/**
 * One setting a plugin's manifest declares, as the API gives it (docs/design.md INT-6): its type and
 * what it is, as the manifest says, so a screen can draw the field from them; a secret's value is always
 * null.
 */
final readonly class PluginSetting
{
    /**
     * @param  string  $key  Its key.
     * @param  PluginSettingType  $type  Its type: what a value sent for it must be.
     * @param  string  $description  What it is, as the manifest describes it, for the screen.
     * @param  bool  $secret  Whether it is a secret.
     * @param  bool  $isSet  Whether it has a value.
     * @param  string|int|float|bool|null  $value  Its value; always null for a secret, which is never shown again.
     * @param  bool  $changeable  Whether it may be changed on this site; false for the setting of a plugin's dev mode where the site decides it, on and not to be turned off on a development site, off and not to be turned on in production. A screen does not offer it.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public string $description,
        public bool $secret,
        public bool $isSet,
        public string|int|float|bool|null $value,
        public bool $changeable,
    ) {}

    /**
     * The answer for a setting.
     *
     * @param  PluginSettingView  $view  The setting as an admin may see it.
     */
    public static function of(PluginSettingView $view): self
    {
        return new self($view->key, $view->type, $view->description, $view->secret, $view->isSet, $view->secret ? null : $view->value, $view->changeable);
    }
}
