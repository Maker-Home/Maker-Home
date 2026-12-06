<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/organization/logo`: remove the organization's logo (docs/design.md OPS-9,
 * `removeOrganizationLogo`), from its "are you sure" in the card The organization on the Settings page;
 * every page's header shows the name again. Back to the Settings page, which says so, or shows the API's
 * refusal in the card.
 */
final readonly class RemoveOrganizationLogo
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The Settings page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $back = $this->urls->route('admin.settings');
        $removed = $this->api->removeOrganizationLogo();
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeOrganizationLogo', SetOrganizationLogo::FORM, $back);
        }

        return $this->outcome->shown($request, $back, 'organizationCard siteBrand');
    }
}
