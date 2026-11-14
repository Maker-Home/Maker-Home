<?php

declare(strict_types=1);

namespace App\Http\Resources\Providers;

use App\Enums\Integrations\ProviderSettingType;
use App\Support\Integrations\ProviderSettingView;

/**
 * One setting a provider's manifest declares, as the API gives it (docs/design.md INT-6): its type and
 * what it is, as the manifest says, so a screen can draw the field from them; a secret's value is always
 * null.
 */
final readonly class ProviderSetting
{
    /**
     * @param  string  $key  Its key.
     * @param  ProviderSettingType  $type  Its type: what a value sent for it must be.
     * @param  string  $description  What it is, as the manifest describes it, for the screen.
     * @param  bool  $secret  Whether it is a secret.
     * @param  bool  $isSet  Whether it has a value.
     * @param  string|int|float|bool|null  $value  Its value; always null for a secret, which is never shown again.
     */
    public function __construct(
        public string $key,
        public ProviderSettingType $type,
        public string $description,
        public bool $secret,
        public bool $isSet,
        public string|int|float|bool|null $value,
    ) {}

    /**
     * The answer for a setting.
     *
     * @param  ProviderSettingView  $view  The setting as an admin may see it.
     */
    public static function of(ProviderSettingView $view): self
    {
        return new self($view->key, $view->type, $view->description, $view->secret, $view->isSet, $view->secret ? null : $view->value);
    }
}
