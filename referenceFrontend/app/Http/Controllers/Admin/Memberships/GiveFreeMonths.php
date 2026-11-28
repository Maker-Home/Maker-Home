<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\GiveFreeMonthsRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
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
 * A person known not to be allowed the press is refused before anything is sent ({@see MembershipPresses}), and the
 * press comes back to the membership's page as it was opened.
 */
final readonly class GiveFreeMonths
{
    /** The form's name on the membership's page. */
    public const string FORM = 'giveFreeMonths';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MembershipPresses  $presses  The page the press comes back to, and whether the person is known not to be allowed it.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private MembershipPresses $presses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `months`, `reason` and the idempotency key.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $backTo = $this->presses->backTo($request, $membershipId);
        if ($this->presses->knownNotPermitted('giveFreeMonths', $membershipId)) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $months = FormInput::wholeNumberOf(FormInput::text($request, 'months'));
        if ($months === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', ['months' => 'Give a whole number of months, from 1 to 12.']), self::FORM, $backTo);
        }
        $given = $this->api->giveFreeMonths($membershipId, new GiveFreeMonthsRequest($months, FormInput::text($request, 'reason')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'giveFreeMonths', self::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, $given->months === 1 ? 'One free month was given.' : $given->months.' free months were given.');
    }
}
