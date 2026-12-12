<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\AssignMembershipRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/memberships`: assign the person the path names a membership (docs/design.md MEM-11,
 * D309, assignMembership), in one of two ways: to be paid by the member, which the API opens pending with an
 * invoice for its first term, or sponsored, without charge, with a reason and an end date where there is one.
 * The reason and the end date are sent for a sponsored membership alone. The API asks for a
 * recent reauthentication, so the first answer may draw the dialog that confirms it is you over the page, and
 * its one answer sends the kept form again. The form carries the idempotency key its page drew, and
 * the sending after the reauthentication carries the same, so a second press, a retry after an unsure answer and the sending
 * again are each answered with the first membership and assign no second one (API-4, R64). A payment choice
 * that is neither of the two cannot be sent, and is answered here as the API answers a malformed field.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class AssignMembership
{
    /** The form's name on its page. */
    public const string FORM = 'assign';

    /** The value of the payment choice for a membership to be paid by the member. */
    public const string PAID = '0';

    /** The value of the payment choice for a sponsored membership. */
    public const string SPONSORED = '1';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The membership's page and the form's.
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
     * @param  Request  $request  The form's request, with `planId`, `withoutCharge`, `reason`, `endsOn` and the key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.memberships.create', ['personId' => $personId]);
        $payment = FormInput::text($request, 'withoutCharge');
        if ($payment !== self::PAID && $payment !== self::SPONSORED) {
            $refusal = new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some of what you entered is not right.', 'The frontend could not send a payment choice that is not in the list.', ['withoutCharge' => 'Choose how it is paid.'], null, null, null, null, null, null, null, null, null, null, null, null));

            return $this->outcome->refused($request, $refusal, 'assignMembership', self::FORM, $backTo);
        }
        $sponsored = $payment === self::SPONSORED;
        $endsOn = FormInput::text($request, 'endsOn');
        $assigned = $this->api->assignMembership(new AssignMembershipRequest(
            $personId,
            FormInput::text($request, 'planId'),
            $sponsored,
            $sponsored ? FormInput::text($request, 'reason') : Omitted::Field,
            $sponsored ? ($endsOn === '' ? null : $endsOn) : Omitted::Field,
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($assigned instanceof Refusal) {
            return $this->outcome->refused($request, $assigned, 'assignMembership', self::FORM, $backTo, []);
        }

        // The membership's page goes back to the person's, as it was opened, so the sentence is drawn there whole.
        $page = OpenedFrom::on($request, $this->urls->route('admin.memberships.show', ['membershipId' => $assigned->id]), $this->urls->route('admin.people.show', ['personId' => $personId], false));

        return $this->outcome->to($page);
    }
}
