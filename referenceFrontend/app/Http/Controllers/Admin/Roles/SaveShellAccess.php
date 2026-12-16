<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSettingRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Roles\ShellAccess;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/roles/shell-access`: save who has a shell on the server, the ticks the report changed sent
 * as a patch of the setting `shellAccessPersonIds` (`changeSetting`, docs/design.md PRM-8, R244), which
 * asks for a reauthentication each time and is audited as every setting is. A person added to the line of
 * pills is added, a person removed from it is taken off, and a person whose pill did not change is not named.
 * A press of a pill's remove mark or of the add control, sent with script off, saves nothing and draws the
 * report again or opens the search of the system admins ({@see FormOutcome::rowsChanged()}). It goes with the setting's
 * version tag the form was drawn with ({@see RecordTags}).
 */
final readonly class SaveShellAccess
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the report.
     * @param  UrlGenerator  $urls  The report's page.
     * @param  FormOutcome  $outcome  The report drawn again, or the search of the system admins, on a press of the line with script off.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Save the changed line.
     *
     * @param  Request  $request  The form, with the ids ticked and those listed when it was drawn.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.roles.holdings');
        $pills = $this->outcome->rowsChanged($request, ListRoleGrants::SHELL_FORM, $backTo);
        if ($pills !== null) {
            return $pills;
        }
        $patch = ShellAccess::patch(FormInput::values($request, ShellAccess::FIELD), FormInput::values($request, ShellAccess::LISTED_FIELD));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('changeSetting', $request, $backTo, ListRoleGrants::SHELL_FORM);
        }
        $saved = $this->api->changeSetting(ShellAccess::SETTING, new ChangeSettingRequest($patch), $etag);
        if ($saved instanceof Refusal) {
            return $this->responses->actionRefused($saved, 'changeSetting', ['settingKey' => ShellAccess::SETTING], $request, $backTo, ListRoleGrants::SHELL_FORM);
        }

        return $this->responses->done($this->urls->route('admin.roles.holdings'), 'Server access saved');
    }
}
