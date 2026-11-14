<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetSettingRequest;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\ShellAccess;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/roles/shellAccess`: save who has a shell on the server, the ticks of the report sent whole
 * as the setting `shellAccessPersonIds` (`setSetting`, docs/design.md PRM-8, R132), which asks for a fresh
 * proof each time and is audited as every setting is. A person left unticked is taken off the list.
 */
final readonly class SaveShellAccess
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the report.
     * @param  UrlGenerator  $urls  The report's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Save the list.
     *
     * @param  Request  $request  The form, with the ids ticked.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $saved = $this->api->setSetting(ShellAccess::SETTING, new SetSettingRequest(array_values(array_unique(FormInput::values($request, ShellAccess::FIELD)))));
        if ($saved instanceof Refusal) {
            return $this->answers->actionRefused($saved, 'setSetting', ['settingKey' => ShellAccess::SETTING], $request);
        }

        return $this->answers->done($this->urls->route('admin.roles.holdings'), 'The list of who has a shell was saved.');
    }
}
