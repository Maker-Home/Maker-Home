<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

use App\Enums\SettingType;
use App\Support\Settings\SettingView;

/**
 * One system setting, as the API gives it (docs/design.md OPS-16, SEC-4). A secret's value is never in
 * an answer: the answer says only whether it is set.
 */
final readonly class Setting
{
    /**
     * @param  string  $key  The setting's key.
     * @param  bool  $secret  Whether it is kept encrypted.
     * @param  bool  $isSet  Whether a value is stored; otherwise it reads its default.
     * @param  SettingType  $type  The type the setting is declared with. A structured value is changed in place with changeSetting.
     * @param  bool  $keyed  Whether the value is an object kept by key, one entry at a time: it is then changed only in place, with changeSetting, and never replaced whole (R244).
     * @param  string|int|bool|array<mixed>|\stdClass|null  $value  The value, whose shape belongs to the setting. Always null for a secret (SEC-4).
     * @param  ?\DateTimeInterface  $updatedAt  When the stored value last changed; null when none is stored.
     * @param  string|int|bool|array<mixed>|\stdClass|null  $default  The value its part declares, which the setting reads when none is stored, and goes back to when it is put back to its default (clearSetting). Null for a setting declared secret.
     */
    public function __construct(
        public string $key,
        public bool $secret,
        public bool $isSet,
        public SettingType $type,
        public bool $keyed,
        public string|int|bool|array|\stdClass|null $value,
        public ?\DateTimeInterface $updatedAt,
        public string|int|bool|array|\stdClass|null $default,
    ) {}

    /**
     * The answer for a setting as stored now.
     *
     * @param  SettingView  $view  The setting.
     */
    public static function of(SettingView $view): self
    {
        return new self(
            $view->declaration->name,
            $view->secret,
            $view->isSet,
            $view->declaration->type,
            $view->declaration->keyed,
            $view->secret ? null : $view->value,
            $view->updatedAt,
            $view->default,
        );
    }
}
