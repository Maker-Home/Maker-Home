<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Roles\AgeBands;
use App\Support\Admin\Roles\UnreadableAnswer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/ageBands`: the age bands beside the permissions, read only (docs/design.md AGE-2,
 * AGE-3, PRM-9): where the setting `ageBands` draws the lines, and which permissions of the catalogue a
 * relationship that holds only under 18 gives. Each band shows the line a new device, area or course
 * starts at for it, the setting `ageBandDefaultLines`, alone where it gives none. The bands and their default
 * lines are changed on the settings screen, whose links are drawn disabled for a person the API says may
 * not read the settings. A refused read of either setting is shown in the bands' card alone.
 */
final readonly class ShowAgeBands
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PermissionCatalogue  $catalogue  The catalogue of permissions.
     * @param  CurrentPerson  $person  Whether the person may read the settings.
     * @param  AdminAnswers  $answers  The page when the API refuses the catalogue.
     * @param  RefusalsForPeople  $refusals  A refused read of the setting, as its card shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PermissionCatalogue $catalogue,
        private CurrentPerson $person,
        private AdminAnswers $answers,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPermissions', 'Age groups');
        }
        try {
            $setting = $this->api->readSetting(AgeBands::SETTING);
        } catch (UnexpectedAnswer $failure) {
            $setting = UnreadableAnswer::of($failure);
        }
        try {
            $defaults = $this->api->readSetting(AgeBands::DEFAULT_LINES_SETTING);
        } catch (UnexpectedAnswer $failure) {
            $defaults = UnreadableAnswer::of($failure);
        }

        return new Response($this->views->make('admin.roles.ageBands', [
            'ageBands' => AgeBands::of($setting instanceof Refusal ? null : $setting->value, $defaults instanceof Refusal ? null : $defaults->value, $permissions),
            'settingRefusal' => $setting instanceof Refusal ? $this->refusals->forPerson($setting, 'readSetting') : null,
            'defaultsRefusal' => $defaults instanceof Refusal ? $this->refusals->forPerson($defaults, 'readSetting') : null,
            'maySeeSetting' => $this->person->holds(PermissionKey::SystemSettingView),
        ])->render());
    }
}
