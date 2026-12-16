<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where the forms of a plan's other people lead back to (docs/design.md MEM-2): the member's Billing page, where
 * the membership's card is, for a form sent from it, and the admin's membership page for one sent from that, as the route the form was
 * sent to names it. The same presses serve both, and only the page and its words differ. On both pages each
 * press acts in place (public/assets/parts.js), redrawing the card of the plan's people ({@see self::PART}).
 */
final readonly class PlanPeoplePages
{
    /** The name of the forms of a plan's people on their page, as their refusal names them: Add a person, Remove and Remove the invitation. */
    public const string FORM = 'planPeople';

    /** The field of an invitation's Send again that names the invitation, so its form has a name, and a key, of its own. */
    public const string INVITATION_FIELD = 'invitation';

    /** What an invitation's id looks like, as the form carries it. */
    private const string ID = Ids::REGEX;

    /** The part every press of the card redraws, on either page: the card, with its count, its rows, Add a person and the refusal of a press. */
    public const string PART = 'planPeople';

    /**
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The name of one person's Send again, as its refusal names it, so its idempotency key is its own.
     *
     * @param  string  $personId  The person's id.
     */
    public static function personForm(string $personId): string
    {
        return self::FORM.'-person-'.$personId;
    }

    /**
     * The name of one invitation's Send again, as its refusal names it, so its idempotency key is its own.
     *
     * @param  string  $invitationId  The invitation's id.
     */
    public static function invitationForm(string $invitationId): string
    {
        return self::FORM.'-invitation-'.$invitationId;
    }

    /**
     * The name an Add a person sent names its refusal by: the invitation's Send again where the form names an
     * invitation by an id that looks like one, or else the card's form.
     *
     * @param  Request  $request  The form's request.
     */
    public static function addForm(Request $request): string
    {
        $invitation = $request->input(self::INVITATION_FIELD);

        return is_string($invitation) && preg_match(self::ID, $invitation) === 1 ? self::invitationForm($invitation) : self::FORM;
    }

    /**
     * The refusal of any form of the card, which the card draws at its top.
     *
     * @param  FormFaults  $faults  What the last form left.
     */
    public static function refusalOf(FormFaults $faults): ?ShownRefusal
    {
        return $faults->form !== null && ($faults->form === self::FORM || str_starts_with($faults->form, self::FORM.'-')) ? $faults->refusal : null;
    }

    /**
     * Whether the form was sent from the member's own page, not an admin's.
     *
     * @param  Request  $request  The form's request.
     */
    public static function own(Request $request): bool
    {
        return ! str_starts_with((string) $request->route()?->getName(), 'admin.');
    }

    /**
     * The page the form leads back to.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $membershipId  The membership's id.
     */
    public function backTo(Request $request, string $membershipId): string
    {
        return self::own($request) ? $this->urls->route('portal.payments') : $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]);
    }
}
