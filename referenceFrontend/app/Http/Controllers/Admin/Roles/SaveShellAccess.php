<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSettingRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Roles\ShellAccess;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/roles/shellAccess`: save who has a shell on the server, the ticks the report changed sent
 * as a patch of the setting `shellAccessPersonIds` (`changeSetting`, docs/design.md PRM-8, R244), which
 * asks for a reauthentication each time and is audited as every setting is. A person ticked is added, a person
 * unticked is taken off, and a person whose tick did not change is not named. It goes with the setting's
 * version tag the form was drawn with ({@see RecordTags}).
 */
final readonly class SaveShellAccess
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the report.
     * @param  UrlGenerator  $urls  The report's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Save the changed ticks.
     *
     * @param  Request  $request  The form, with the ids ticked and those listed when it was drawn.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.roles.holdings');
        $patch = ShellAccess::patch(FormInput::values($request, ShellAccess::FIELD), FormInput::values($request, ShellAccess::LISTED_FIELD));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('changeSetting', $request, $backTo, ListGivenRoles::SHELL_FORM);
        }
        $saved = $this->api->changeSetting(ShellAccess::SETTING, new ChangeSettingRequest($patch), $etag);
        if ($saved instanceof Refusal) {
            return $this->responses->actionRefused($saved, 'changeSetting', ['settingKey' => ShellAccess::SETTING], $request, $backTo, ListGivenRoles::SHELL_FORM);
        }

        return $this->responses->done($this->urls->route('admin.roles.holdings'), 'Server access saved');
    }
}
