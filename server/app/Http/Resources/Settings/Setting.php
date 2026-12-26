<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Enums\Integrations\ListedCapability;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Support\Contract\Example;
use App\Support\Settings\SettingView;

/**
 * One system setting, as the API gives it (OPS-16, SEC-4). A secret's value is never in
 * an answer: the answer says only whether it is set.
 */
#[Example(['key' => 'organizationName', 'group' => 'sysSettings', 'secret' => false, 'hasValue' => true, 'type' => 'text', 'keyed' => false, 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'value' => 'Sample Workshop', 'updatedAt' => '2030-03-02T19:40:00Z', 'default' => ''])]
final readonly class Setting
{
    /**
     * @param  string  $key  The setting's key.
     * @param  SettingGroup  $group  The group of the admin screens the setting is listed under, as its part declares it.
     * @param  bool  $secret  Whether it is kept encrypted.
     * @param  bool  $hasValue  Whether a value is stored; otherwise it reads its default.
     * @param  SettingType  $type  The type the setting is declared with. A structured value is changed in place with changeSetting.
     * @param  bool  $keyed  Whether the value is an object kept by key, one entry at a time: it is then changed only in place, with changeSetting, and never replaced whole (OPS-16).
     * @param  ?ListedCapability  $pluginCapability  For a text setting whose value is a plugin's id, empty for none, the capability of the plugins it may name (listPlugins); null for any other.
     * @param  ?string  $transportSetting  For a text setting whose value is a destination, empty for none, the key of the setting whose value is the id of the message transport the destination is at (listDestinations); null for any other.
     * @param  ?SettingType  $itemType  For a structured setting whose value is a list of plain values, the type of each, `text` or `integer`; null for any other.
     * @param  string|int|bool|array<mixed>|\stdClass|null  $value  The value, whose shape belongs to the setting. Always null for a secret (SEC-4).
     * @param  ?\DateTimeInterface  $updatedAt  When the stored value last changed; null when none is stored.
     * @param  string|int|bool|array<mixed>|\stdClass|null  $default  The value its part declares, which the setting reads when none is stored, and goes back to when it is put back to its default (clearSetting). Null for a setting declared secret.
     */
    public function __construct(
        public string $key,
        public SettingGroup $group,
        public bool $secret,
        public bool $hasValue,
        public SettingType $type,
        public bool $keyed,
        public ?ListedCapability $pluginCapability,
        public ?string $transportSetting,
        public ?SettingType $itemType,
        public string|int|bool|array|\stdClass|null $value,
        public ?\DateTimeInterface $updatedAt,
        public string|int|bool|array|\stdClass|null $default,
    ) {}

    /** The answer for a setting as stored now. */
    public static function of(SettingView $view): self
    {
        return new self(
            $view->declaration->name,
            $view->group,
            $view->secret,
            $view->hasValue,
            $view->declaration->type,
            $view->declaration->keyed,
            $view->declaration->pluginCapability === null ? null : ListedCapability::from($view->declaration->pluginCapability->value),
            $view->declaration->transportSetting,
            $view->declaration->itemType,
            $view->secret ? null : $view->value,
            $view->updatedAt,
            $view->default,
        );
    }
}
