<?php

declare(strict_types=1);

namespace App\Support\Portal;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where the forms of a plan's other people lead back to (docs/design.md MEM-2): the member's Billing page, where
 * the membership's card is, for a form sent from it, and the admin's membership page for one sent from that, as the route the form was
 * sent to names it. The same presses serve both, and only the page and its words differ.
 */
final readonly class PlanPeoplePages
{
    /** The name of the forms of a plan's people on their page, as their refusal names them. */
    public const string FORM = 'planPeople';

    /**
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(private UrlGenerator $urls) {}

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
