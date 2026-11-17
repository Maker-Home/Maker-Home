<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Items;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\MembershipWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/services/holdings/{recurringItemId}/ending`: end a holding (docs/design.md SVC-8,
 * endRecurringItem): it renews no more and runs to the end of what is paid, with nothing given back, and
 * its unit stays held until it is found empty. A holding asked to end already is answered as it is, so a
 * second press changes nothing. Back to the holding's page.
 */
final readonly class EndHolding
{
    /** The form's name on the holding's page. */
    public const string FORM = 'endHolding';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The holding's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $recurringItemId  The holding's id, from the path.
     */
    public function __invoke(Request $request, string $recurringItemId): RedirectResponse
    {
        $page = $this->urls->route('admin.items.holding', ['recurringItemId' => $recurringItemId]);
        $ended = $this->api->endRecurringItem($recurringItemId);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endRecurringItem', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, $ended->paidThrough === null
            ? $ended->item->name.' renews no more.'
            : $ended->item->name.' renews no more. It runs until '.MembershipWords::day($ended->paidThrough).'.');
    }
}
