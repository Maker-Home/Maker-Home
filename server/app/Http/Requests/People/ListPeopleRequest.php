<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\ShownWith;

/**
 * The input of listing people (docs/design.md ADM-1, API-5): words to search for, the filters, the order
 * and the page, each optional, as {@see PersonListFields} reads them, and the course whose people it keeps
 * to, with whether they completed it (EVT-1).
 */
#[Describes('Words to find in the display name, and in the legal name or the email address for a caller who sees those of everyone.', field: 'search')]
#[Describes('Only people with a membership of this standing.', field: 'standing')]
#[Describes('Only people with a membership on this plan.', field: 'planId')]
#[Describes('Only people who are, or are not, suspended.', field: 'suspended')]
#[Describes('Only people who have, or have not, a sign-in.', field: 'hasSignIn')]
#[Describes('Only people who have, or have not, an account tied at a chat transport (SLK-2).', field: 'hasChatAccount')]
#[Describes('Only people whose saved payment method is so now: none that can be charged, one that can be charged, or one kept by a payment company that the payment settings do not offer at checkout. It asks the permission to view payment methods for everyone.', field: 'savedMethod')]
#[Describes('Only people who do, or do not, hold every certification required to enter, each current now as the access decider counts a holding. Where nothing is required to enter, everyone holds it.', field: 'holdsCertificationsToEnter')]
#[Describes('Only the people of this course, by its id: for a caller who lists every person, the people its instructors would see, everyone registered for a class of it and, where its roster scope is `notCompleted`, every member in good standing who has not completed it; for an instructor, their students through it. A course not on record is refused with unknownReference. A course whose roster scope is `notCompleted` tells who is in good standing, so a caller who lists every person names it only where they may see standing (the permission a person\'s membership asks for every person), or it is refused with permissionMissing naming it; its instructors are not asked it.', field: 'course')]
#[Describes('Only people who have, or have not, completed the course `course` names: who hold, counting now, every certification it grants, so nobody has completed a course that grants none. Sent without `course` it is refused with malformed. It asks the permission certifications.holding.view for each certification the course grants, a holding of it limited to the course counting, or it is refused with permissionMissing.', field: 'courseCompleted', checkedBeyondRules: true)]
#[Describes('Only people who have, or have not, a coming registration: one not canceled, for an event not canceled that has a meeting not yet ended. It asks events.registration.viewAll for every person, or it is refused with permissionMissing naming it.', field: 'hasComingRegistration')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
#[Filter('search', reads: 'displayName')]
#[Filter('standing')]
#[Filter('planId', reads: 'plan')]
#[Filter('suspended')]
#[Filter('hasSignIn', reads: 'signInAddress')]
#[Filter('hasChatAccount', reads: 'contactPoints')]
#[Filter('savedMethod', shownWith: new ShownWith(Permission::MoneyPaymentMethodView))]
#[Filter('holdsCertificationsToEnter', shownWith: new ShownWith(Permission::CertificationsHoldingView))]
#[Filter('course', reads: 'id')]
#[Filter('courseCompleted', shownWith: new ShownWith(Permission::CertificationsHoldingView))]
#[Filter('hasComingRegistration', shownWith: new ShownWith(Permission::EventsRegistrationViewAll))]
final class ListPeopleRequest extends ApiRequest
{
    use PagedRequest;
    use PersonListFields;

    /**
     * The search, the filters, the order, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
