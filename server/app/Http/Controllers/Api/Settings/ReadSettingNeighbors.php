<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Http\Requests\Settings\ReadSettingNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Services\Settings\SettingsStore;
use App\Support\RecordKey;
use App\Support\SettingDeclaration;

/**
 * Read where a setting stands in the list of settings (docs/design.md ADM-1, OPS-16): the settings before and
 * after it in the list's own order, by name, its place and the total, so that a setting's page can step through
 * the list. The list shows every caller who may read it every declared setting, or those of the keys its filter
 * names, so the read takes that filter and is read as the list is, under its permission. A name no part declares is not found, as
 * reading the setting is. Each neighbor is named by its key, as the setting's path names it, and by that key
 * again as its name, the one field of the list's row that names it; nothing of its value is given, a secret's
 * least of all. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadSettingNeighbors
{
    /**
     * @param  SettingsStore  $settings  The list.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * The setting's place.
     *
     * @param  ReadSettingNeighborsRequest  $request  The list's filter.
     * @param  SettingDeclaration  $settingKey  The setting the path named.
     */
    public function __invoke(ReadSettingNeighborsRequest $request, SettingDeclaration $settingKey): ListNeighbors
    {
        $neighbors = $this->settings->neighbors($settingKey, $request->settingKeys());

        return ListNeighbors::of($neighbors->map(static fn (SettingDeclaration $setting): ListNeighbor => new ListNeighbor(RecordKey::of($setting->name, SettingDeclaration::NAME_PATTERN), $setting->name)));
    }
}
