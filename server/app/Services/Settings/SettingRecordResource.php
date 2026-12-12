<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Settings\ReadSetting;
use App\Http\Resources\Settings\Setting;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\SettingDeclaration;

/**
 * A setting as its read gives it, built again under the locks its writers take ({@see SettingsStore}), for the
 * check of a write's `If-Match` (docs/design.md API-26, OPS-9): what {@see ReadSetting} answers, and nothing to a
 * caller without the permission the read declares ({@see ReadPermission}), who so drew no version.
 */
final readonly class SettingRecordResource implements PathRecordResource
{
    /** The path parameter that names a setting. */
    public const string PARAMETER = 'settingKey';

    /**
     * @param  SettingsStore  $settings  The setting as stored, under its writers' locks.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private SettingsStore $settings,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the setting's locks, and answer it as its read would; nothing where the read would refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the setting's declaration among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?Setting
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof SettingDeclaration || ! $this->reads->isGranted($caller, ReadSetting::class)) {
            return null;
        }

        return Setting::of($this->settings->viewToWrite($named));
    }
}
