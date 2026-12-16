<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Roles\AgeBands;
use App\Support\Admin\Roles\UnreadableResponse;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/age-bands`: the age bands beside the permissions, read only (docs/design.md AGE-2,
 * AGE-3, PRM-9): where the setting `ageBands` draws the lines, and which permissions of the catalogue a
 * relationship that holds only under 18 gives. Each band shows the line a new device, area or program
 * starts at for it, the setting `ageBandDefaultLines`, alone where it gives none. The bands and their default
 * lines are changed on the settings screen, whose links are drawn disabled for a person the API says may
 * not read the settings. A refused read of either setting is shown in the bands' card alone.
 */
final readonly class ShowAgeBands
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PermissionCatalogue  $catalogue  The catalogue of permissions.
     * @param  AdminResponses  $responses  The page when the API refuses the catalogue.
     * @param  RefusalsForPeople  $refusals  A refused read of the setting, as its card shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PermissionCatalogue $catalogue,
        private AdminResponses $responses,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return $this->responses->refusedPage($permissions, 'listPermissions', 'Age groups');
        }
        // Once the catalogue is given, the two settings, together.
        $askedSetting = $this->pool->readSetting(AgeBands::SETTING);
        $askedDefaults = $this->pool->readSetting(AgeBands::DEFAULT_LINES_SETTING);
        try {
            $setting = $askedSetting->answer();
        } catch (UnexpectedAnswer $failure) {
            $setting = UnreadableResponse::of($failure);
        }
        try {
            $defaults = $askedDefaults->answer();
        } catch (UnexpectedAnswer $failure) {
            $defaults = UnreadableResponse::of($failure);
        }

        return new Response($this->views->make('admin.roles.ageBands', [
            'ageBands' => AgeBands::of($setting instanceof Refusal ? null : $setting->value, $defaults instanceof Refusal ? null : $defaults->value, $permissions),
            'settingRefusal' => $setting instanceof Refusal ? $this->refusals->forPerson($setting, 'readSetting') : null,
            'defaultsRefusal' => $defaults instanceof Refusal ? $this->refusals->forPerson($defaults, 'readSetting') : null,
        ])->render());
    }
}
