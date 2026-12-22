<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Settings;

use App\Http\Requests\Settings\ListSettingsRequest;
use App\Http\Resources\Settings\Setting;
use App\Http\Resources\Settings\SettingList;
use App\Services\Settings\SettingsStore;
use App\Support\Refusal;

/**
 * List the system settings (docs/design.md OPS-9, OPS-16, SEC-4): every setting a part declares, in name
 * order, with its value in force, or only those of some keys. A secret shows only whether it is set.
 */
final readonly class ListSettings
{
    /**
     * @param  SettingsStore  $settings  The settings.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * One page of the settings.
     *
     * @param  ListSettingsRequest  $request  The keys asked for, and the page.
     * @return SettingList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSettingsRequest $request): SettingList|Refusal
    {
        $page = $this->settings->page($request->page(), $request->settingKeys());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new SettingList(array_map(Setting::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
