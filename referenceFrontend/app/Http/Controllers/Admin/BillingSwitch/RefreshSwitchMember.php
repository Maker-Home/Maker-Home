<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/billingSwitch/people/{personId}/importRefresh`: bring the member of one row of the Billing
 * switch page up to date from the source (docs/design.md MIG-29, MIG-14, refreshPersonFromImport), so
 * that the row can be switched on the source's word as it stands now. The run is worked in the
 * background, so the list comes back, as it was filtered, with the row that names the membership sent
 * (`membershipId`) saying that it is being refreshed and offering Reload ({@see ListBillerSwitches::REFRESHING}).
 * A refusal is drawn in the row, in the API's words.
 */
final readonly class RefreshSwitchMember
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * The name of a row's Refresh on the page, as its refusal names it.
     *
     * @param  string  $membershipId  The row's membership.
     */
    public static function form(string $membershipId): string
    {
        return 'refresh-'.$membershipId;
    }

    /**
     * Start it.
     *
     * @param  Request  $request  The press, with the row's `membershipId`.
     * @param  string  $personId  The member's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $membershipId = FormInput::text($request, 'membershipId');
        $list = $this->urls->route(BillerSwitchList::ROUTE);
        $backTo = MoneyForms::backToList($request, $list) ?? $list;
        $run = $this->api->refreshPersonFromImport($personId);
        if ($run instanceof Refusal) {
            return $this->outcome->refused($request, $run, 'refreshPersonFromImport', self::form($membershipId), $backTo);
        }
        $this->outcome->keep(ListBillerSwitches::REFRESHING, ['membershipId' => $membershipId]);

        return $this->outcome->done($request, $backTo, 'The refresh from the source has started.');
    }
}
