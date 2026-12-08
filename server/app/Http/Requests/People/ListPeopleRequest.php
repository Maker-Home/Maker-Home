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
 * and the page, each optional, as {@see PersonListFields} reads them, the three filters on a course among
 * them (EVT-1).
 */
#[Describes('Words to find in the display name, and in the legal name or the email address for a caller who sees those of everyone.', field: 'search')]
#[Describes('Only people with a membership of this standing.', field: 'standing')]
#[Describes('Only people who do, or do not, stand pending now only because their paid first term waits for the course their plan names (MEM-24): new members waiting for that course, a member for classes and events alone.', field: 'firstTermWaits')]
#[Describes('Only people with a membership on this plan.', field: 'planId')]
#[Describes('Only people who are, or are not, suspended.', field: 'suspended')]
#[Describes('Only people who have, or have not, a sign-in.', field: 'hasSignIn')]
#[Describes('Only people whose saved payment method is so now: none that can be charged, one that can be charged, or one kept by a payment company that the payment settings do not offer at checkout. It asks the permission to view payment methods for everyone.', field: 'savedMethod')]
#[Describes('Only people who do, or do not, hold every certification required to enter, each current now as the access decider counts a holding. Where nothing is required to enter, everyone holds it.', field: 'holdsCertificationsToEnter')]
#[Describes('Only the people registered for a class of this course, by its id: a registration not canceled, of any class of it, past or coming. For an instructor, their students alone. A course not on record is refused with unknownReference.', field: 'registeredForCourseId')]
#[Describes('Only the people who have completed this course, by its id: who hold, counting now, every certification it grants, so nobody has completed a course that grants none. It reaches everyone the list holds. A course not on record is refused with unknownReference. It asks the permission certifications.certificationHolding.view for each certification the course grants, a holding of it limited to the course counting, or it is refused with permissionMissing.', field: 'completedCourseId')]
#[Describes('Only the people who have not completed this course, by its id, as completedCourseId says what completing is: with standing good, the members who still need it. It reaches everyone the list holds. A course not on record is refused with unknownReference. It asks the permission certifications.certificationHolding.view for each certification the course grants, a holding of it limited to the course counting, or it is refused with permissionMissing.', field: 'notCompletedCourseId')]
#[Describes('Only people who have, or have not, a coming registration: one not canceled, for an event not canceled that has a meeting not yet ended. It asks events.eventRegistration.view for every person, or it is refused with permissionMissing naming it.', field: 'hasComingRegistration')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
#[Filter('search', reads: 'displayName')]
#[Filter('standing')]
#[Filter('firstTermWaits', reads: 'standing')]
#[Filter('planId', reads: 'plan')]
#[Filter('suspended')]
#[Filter('hasSignIn', reads: 'signInAddress')]
#[Filter('savedMethod', shownWith: new ShownWith(Permission::MoneyPaymentMethodView))]
#[Filter('holdsCertificationsToEnter', shownWith: new ShownWith(Permission::CertificationsCertificationHoldingView))]
#[Filter('registeredForCourseId', reads: 'id')]
#[Filter('completedCourseId', shownWith: new ShownWith(Permission::CertificationsCertificationHoldingView))]
#[Filter('notCompletedCourseId', shownWith: new ShownWith(Permission::CertificationsCertificationHoldingView))]
#[Filter('hasComingRegistration', shownWith: new ShownWith(Permission::EventsEventRegistrationView))]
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
