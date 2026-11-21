<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\GiveFreeMonthsRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/freeMonths`: give a membership free months, from the box on its
 * page (docs/design.md PAY-73, giveFreeMonths): how many, 1 to 12, and a reason the member reads on their
 * invoice. The API asks for a recent reauthentication, so the first answer may draw the dialog that
 * confirms it is you over the page, and its one answer sends the kept form again. The form carries the
 * idempotency key the page drew ({@see IdempotencyKeys}), so a second press gives nothing twice. A number
 * of months that is not a whole number is marked on its field and nothing is sent; every other refusal is
 * the server's, drawn in the box in its words.
 */
final readonly class GiveFreeMonths
{
    /** The form's name on the membership's page. */
    public const string FORM = 'giveFreeMonths';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The membership's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The refusal of a form that was not sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `months`, `reason` and the idempotency key.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]);
        $months = FormInput::wholeNumberOf(FormInput::text($request, 'months'));
        if ($months === null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', ['months' => 'Give a whole number of months, from 1 to 12.']), self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $given = $this->api->giveFreeMonths($membershipId, new GiveFreeMonthsRequest($months, FormInput::text($request, 'reason')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'giveFreeMonths', self::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, $given->months === 1 ? 'One free month was given.' : $given->months.' free months were given.');
    }
}
