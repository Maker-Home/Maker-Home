<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Household;

use App\Http\Controllers\Portal\Registrations\Cancellations;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/household/people/{personId}/registrations/{eventRegistrationId}/cancellation`: the
 * signed-in person cancels a registration they made and paid for another person on their family account,
 * from that person's page of the account (docs/design.md EVT-7, PRM-15, `cancelEventRegistration`), and
 * goes back to it. Whether they may is the server's alone: it gives the cancel to whoever registered the
 * seat, and what is given back goes to the method that paid, or to the payer's credit
 * ({@see Cancellations}). Each registration's box is a form of its own ({@see self::form()}).
 */
final readonly class CancelHouseholdRegistration
{
    /** The form's name on the person's page, as its refusal names it. */
    public const string FORM = 'cancelHouseholdRegistration';

    /** What the page says once the registration is canceled. */
    public const string DONE = 'The registration is canceled.';

    /**
     * The name of one registration's cancel box, as its refusal names it.
     *
     * @param  string  $eventRegistrationId  The registration's id.
     */
    public static function form(string $eventRegistrationId): string
    {
        return self::FORM.'-'.$eventRegistrationId;
    }

    /**
     * The refusal of any registration's cancel, which the page draws above the registrations.
     *
     * @param  FormFaults  $faults  What the last form left.
     */
    public static function refusalOf(FormFaults $faults): ?ShownRefusal
    {
        return $faults->form !== null && str_starts_with($faults->form, self::FORM.'-') ? $faults->refusal : null;
    }

    /**
     * @param  Cancellations  $cancellations  Cancels.
     * @param  UrlGenerator  $urls  The person's page.
     */
    public function __construct(
        private Cancellations $cancellations,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cancel.
     *
     * @param  Request  $request  The form, with its idempotency key and the registration's version tag.
     * @param  string  $personId  The person whose page it is, from the path.
     * @param  string  $eventRegistrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $eventRegistrationId): RedirectResponse
    {
        return $this->cancellations->cancel($request, $eventRegistrationId, self::form($eventRegistrationId), $this->urls->route('portal.household.person', ['personId' => $personId]), done: self::DONE);
    }
}
