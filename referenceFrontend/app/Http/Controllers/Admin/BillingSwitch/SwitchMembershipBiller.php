<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiClient;
use App\ApiClient\MembershipBiller;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SwitchMembershipBillerRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/billing-switch/memberships/{membershipId}/biller`: switch one membership to billing here, or
 * hand it back to the source (docs/design.md MIG-14, W-78 step 5, W-86, switchMembershipBiller), from its
 * row's "are you sure" on the Billing switch page. The form says which (`billedBy`: `here` or
 * `importSource`) and carries the reason as typed, which is sent where it is not empty, its own
 * idempotency key ({@see IdempotencyKeys}), which comes back after an answer whose outcome is not known,
 * and the row's version tag, sent back as it came ({@see RecordTags}).
 * Whether it may be done is the server's alone: nothing is checked here, so a hand-back with no reason is
 * sent and refused in the server's words. Back to the list as it was filtered, with what was done; a
 * refusal goes back to it with the row's box open, the server's words in it and the reason put back, and
 * a reauthentication the server asks for opens the dialog that confirms it is you. What was done is said
 * by who bills the membership in the server's answer, not by what was sent.
 */
final readonly class SwitchMembershipBiller
{
    /** The name under which a hand back keeps, for the rows it redraws, what is still to be done at the source. */
    public const string HANDED_BACK = 'membershipHandedBack';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A form that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
    ) {}

    /**
     * The name of a row's form on the page, as its refusal names it: one for each way, Switch and Hand
     * back, so a key kept for one is never sent with the other.
     *
     * @param  string  $membershipId  The row's membership.
     * @param  ?MembershipBiller  $billedBy  Who the form makes bill it; null for a form that names neither.
     */
    public static function form(string $membershipId, ?MembershipBiller $billedBy): string
    {
        return 'biller-'.$membershipId.($billedBy === null ? '' : '-'.$billedBy->value);
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `billedBy`, `reason`, the idempotency key and the row's tag.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $list = $this->urls->route(BillerSwitchList::ROUTE);
        $backTo = MoneyForms::backToList($request, $list) ?? $list;
        $billedBy = MembershipBiller::tryFrom(FormInput::text($request, 'billedBy'));
        $form = self::form($membershipId, $billedBy);
        if ($billedBy === null) {
            return $this->forms->notSent($request, $form, $backTo, ['billedBy' => 'Use Switch or Hand back in the membership\'s row.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'switchMembershipBiller', $form, $backTo);
        }
        $reason = trim(FormInput::text($request, 'reason'));
        $result = $this->api->switchMembershipBiller($membershipId, new SwitchMembershipBillerRequest($billedBy, $reason === '' ? Omitted::Field : $reason), $etag, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($result instanceof Refusal) {
            return $this->outcome->refused($request, $result, 'switchMembershipBiller', $form, $backTo, ['membershipId' => $membershipId]);
        }
        if ($result->billedBy !== MembershipBiller::Here) {
            $this->outcome->keep(self::HANDED_BACK, ['words' => "{$result->membership->person->name}'s membership is billed at the source again. Turn its automatic renewal back on there."]);
        }

        return $this->outcome->shown($request, $backTo, ListBillerSwitches::ROWS);
    }
}
