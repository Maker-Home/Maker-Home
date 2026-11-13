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
     * @param  bool  $structured  Whether the value is structured, and so is changed in place with patchSetting.
     * @param  string|int|bool|array<mixed>|null  $value  The value, whose shape belongs to the setting. Always null for a secret (SEC-4).
     * @param  ?\DateTimeInterface  $updatedAt  When the stored value last changed; null when none is stored.
     */
    public function __construct(
        public string $key,
        public bool $secret,
        public bool $isSet,
        public bool $structured,
        public string|int|bool|array|null $value,
        public ?\DateTimeInterface $updatedAt,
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
            $view->declaration->type === SettingType::Structured,
            $view->secret ? null : $view->value,
            $view->updatedAt,
        );
    }
}
