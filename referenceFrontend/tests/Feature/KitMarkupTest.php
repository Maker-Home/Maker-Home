<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * The kit draws a button, a field, a status, an alert and the notice, and every page has a head
 * (docs/codingStandards.md, Pages). Every view is walked, its comments removed, and each is read for
 * what it writes by hand that a component draws:
 * - `notice`: a done line, or a refusal that names no form, drawn by a view and not by `<x-notices>` in
 *   the shell: the include admin.shared.done, the components that drew one, or an element marked
 *   data-mh-notice that is not `<x-refusal>`;
 * - `button`: a `<button>`, an element of the class btn, or an input that sends a form, not `<x-button>`;
 * - `field`: an input a person fills in, a select or a textarea, not `<x-field>`;
 * - `badge`: an element of the class badge, not `<x-status>`;
 * - `alert`: an element of the class alert, not `<x-alert>` or `<x-refusal>`;
 * - `head`: a page, a view that opens a layout and is not a form's own page, with no `<x-page-header>`;
 * - `buttonPlace`: a button of a page that stands outside the page's head, a card, a row, a tab or a
 *   form. Only a page is read for this: a view a page includes stands wherever the page puts it.
 * A component's own view is not read for the markup it is.
 *
 * What breaks a rule today is named in {@see NOT_MOVED}, each list in order. A view named there that now
 * keeps the rule fails the test, so each list only shrinks.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class KitMarkupTest extends TestCase
{
    /**
     * The views that draw by hand what the kit draws, for each rule, each list in order.
     *
     * @var array<string, list<string>>
     */
    private const array NOT_MOVED = [
        'notice' => [
            'admin/courses/show.blade.php',
            'admin/events/show.blade.php',
            'components/refusal.blade.php',
        ],
        'button' => [
            'admin/announcements/index.blade.php',
            'admin/announcements/review.blade.php',
            'admin/announcements/show.blade.php',
            'admin/audit/index.blade.php',
            'admin/billingSwitch/index.blade.php',
            'admin/billingSwitch/shadowBilling.blade.php',
            'admin/broadcasts/index.blade.php',
            'admin/broadcasts/send.blade.php',
            'admin/broadcasts/show.blade.php',
            'admin/certifications/find.blade.php',
            'admin/certifications/givesCard.blade.php',
            'admin/certifications/grant.blade.php',
            'admin/certifications/index.blade.php',
            'admin/certifications/personCard.blade.php',
            'admin/certifications/requiresCard.blade.php',
            'admin/certifications/show.blade.php',
            'admin/classDemand/accept.blade.php',
            'admin/classDemand/demand.blade.php',
            'admin/classDemand/offers.blade.php',
            'admin/classDemand/requests.blade.php',
            'admin/classDemand/suggestions.blade.php',
            'admin/clients/index.blade.php',
            'admin/clients/registered.blade.php',
            'admin/clients/show.blade.php',
            'admin/closures/events.blade.php',
            'admin/closures/index.blade.php',
            'admin/closures/liftReview.blade.php',
            'admin/closures/period.blade.php',
            'admin/closures/review.blade.php',
            'admin/closures/show.blade.php',
            'admin/courses/findInstructor.blade.php',
            'admin/courses/index.blade.php',
            'admin/courses/show.blade.php',
            'admin/directorySyncs/form.blade.php',
            'admin/directorySyncs/index.blade.php',
            'admin/documents/form.blade.php',
            'admin/documents/head.blade.php',
            'admin/documents/index.blade.php',
            'admin/documents/show.blade.php',
            'admin/documents/version.blade.php',
            'admin/eventCategories/index.blade.php',
            'admin/events/accessLog.blade.php',
            'admin/events/changeRequest.blade.php',
            'admin/events/classPicture.blade.php',
            'admin/events/classTime.blade.php',
            'admin/events/edit.blade.php',
            'admin/events/findInstructor.blade.php',
            'admin/events/findRegistrant.blade.php',
            'admin/events/index.blade.php',
            'admin/events/instructors.blade.php',
            'admin/events/listings/card.blade.php',
            'admin/events/registrations.blade.php',
            'admin/events/repeatFields.blade.php',
            'admin/events/saveAnyway.blade.php',
            'admin/events/show.blade.php',
            'admin/feedback/show.blade.php',
            'admin/hardware/index.blade.php',
            'admin/home/index.blade.php',
            'admin/hooks/delivery.blade.php',
            'admin/hooks/incomingOne.blade.php',
            'admin/hooks/new.blade.php',
            'admin/hooks/secret.blade.php',
            'admin/hooks/subscription.blade.php',
            'admin/hooks/subscriptions.blade.php',
            'admin/imports/confirmLink.blade.php',
            'admin/imports/findPerson.blade.php',
            'admin/imports/unplacedActions.blade.php',
            'admin/instructorPay/approved.blade.php',
            'admin/instructorPay/paid.blade.php',
            'admin/instructorPay/payment.blade.php',
            'admin/instructorPay/recordPayment.blade.php',
            'admin/instructorPay/void.blade.php',
            'admin/instructorPay/waiting.blade.php',
            'admin/jobs/index.blade.php',
            'admin/jobs/queue.blade.php',
            'admin/jobs/schedulable.blade.php',
            'admin/keys/index.blade.php',
            'admin/keys/made.blade.php',
            'admin/keys/show.blade.php',
            'admin/limits/blocked.blade.php',
            'admin/limits/checkout.blade.php',
            'admin/limits/index.blade.php',
            'admin/lists/findPerson.blade.php',
            'admin/mailingLists/index.blade.php',
            'admin/mailingLists/show.blade.php',
            'admin/memberships/changePlan.blade.php',
            'admin/memberships/freeMonthsCard.blade.php',
            'admin/memberships/plan.blade.php',
            'admin/memberships/plans.blade.php',
            'admin/memberships/reviewPlanChange.blade.php',
            'admin/memberships/show.blade.php',
            'admin/money/accounts/show.blade.php',
            'admin/money/billing/payer.blade.php',
            'admin/money/billing/renewals.blade.php',
            'admin/money/billing/runs.blade.php',
            'admin/money/discountCodes/head.blade.php',
            'admin/money/discountCodes/index.blade.php',
            'admin/money/disputes/show.blade.php',
            'admin/money/invoices/show.blade.php',
            'admin/money/paymentSettings/index.blade.php',
            'admin/money/payments/charge.blade.php',
            'admin/money/payments/index.blade.php',
            'admin/money/payments/refundOrder.blade.php',
            'admin/money/payments/show.blade.php',
            'admin/money/recovery/index.blade.php',
            'admin/money/recovery/show.blade.php',
            'admin/money/taxes/index.blade.php',
            'admin/notifications/show.blade.php',
            'admin/people/access.blade.php',
            'admin/people/accessCardsCard.blade.php',
            'admin/people/activityCard.blade.php',
            'admin/people/agreementsCard.blade.php',
            'admin/people/channelsCard.blade.php',
            'admin/people/detailsCard.blade.php',
            'admin/people/find.blade.php',
            'admin/people/guardiansCard.blade.php',
            'admin/people/head.blade.php',
            'admin/people/identityChecksCard.blade.php',
            'admin/people/importCard.blade.php',
            'admin/people/index.blade.php',
            'admin/people/membershipsCard.blade.php',
            'admin/people/merge.blade.php',
            'admin/people/rolesCard.blade.php',
            'admin/people/signInCard.blade.php',
            'admin/places/index.blade.php',
            'admin/places/list.blade.php',
            'admin/places/retire.blade.php',
            'admin/places/sessionsCard.blade.php',
            'admin/places/show.blade.php',
            'admin/plugins/index.blade.php',
            'admin/plugins/sections/importRuns.blade.php',
            'admin/plugins/show.blade.php',
            'admin/profileFields/index.blade.php',
            'admin/queues/index.blade.php',
            'admin/queues/securityEvent.blade.php',
            'admin/queues/show.blade.php',
            'admin/refused.blade.php',
            'admin/reports/index.blade.php',
            'admin/reports/schedules.blade.php',
            'admin/reports/show.blade.php',
            'admin/reports/views.blade.php',
            'admin/roles/ageBands.blade.php',
            'admin/roles/form.blade.php',
            'admin/roles/holdings.blade.php',
            'admin/roles/index.blade.php',
            'admin/roles/people.blade.php',
            'admin/roles/person.blade.php',
            'admin/roles/review.blade.php',
            'admin/sessions/index.blade.php',
            'admin/sessions/made.blade.php',
            'admin/settings/index.blade.php',
            'admin/settings/show.blade.php',
            'admin/store/index.blade.php',
            'admin/store/personCard.blade.php',
            'admin/store/show.blade.php',
            'admin/store/unit.blade.php',
            'admin/system/migrations.blade.php',
            'checkout/show.blade.php',
            'components/account-menu.blade.php',
            'components/badge-dialog.blade.php',
            'components/badge-notices.blade.php',
            'components/calendar.blade.php',
            'components/calendar/event.blade.php',
            'components/certification.blade.php',
            'components/code-panel.blade.php',
            'components/confirm-action.blade.php',
            'components/confirm-dialog.blade.php',
            'components/discount-code.blade.php',
            'components/donation-line.blade.php',
            'components/feedback-widget.blade.php',
            'components/layouts/public.blade.php',
            'components/list-bar.blade.php',
            'components/list-bar/pill.blade.php',
            'components/modal-page.blade.php',
            'components/onboarding/step.blade.php',
            'components/open-link.blade.php',
            'components/permissions/card.blade.php',
            'components/permissions/info.blade.php',
            'components/permissions/row.blade.php',
            'components/permissions/toolbar.blade.php',
            'components/permitted-action.blade.php',
            'components/photo-field.blade.php',
            'components/recurring.blade.php',
            'components/refusal.blade.php',
            'components/register/to-sign.blade.php',
            'components/repeater.blade.php',
            'components/repeater/row.blade.php',
            'components/roster/row.blade.php',
            'components/roster/sheet.blade.php',
            'components/scan-panel.blade.php',
            'components/search-link.blade.php',
            'components/sign-in-form.blade.php',
            'components/stepping.blade.php',
            'components/theme-choice.blade.php',
            'components/theme-menu.blade.php',
            'components/tour/again.blade.php',
            'components/tour/offer.blade.php',
            'components/tour/start.blade.php',
            'components/version-body.blade.php',
            'confirm/again.blade.php',
            'confirm/nothing.blade.php',
            'confirm/sent.blade.php',
            'confirmLink/opened.blade.php',
            'confirmLink/refused.blade.php',
            'confirmLink/sent.blade.php',
            'devBar/call.blade.php',
            'devBar/callPart.blade.php',
            'events/linkRow.blade.php',
            'events/membersCard.blade.php',
            'hardware/setUp.blade.php',
            'hardware/tablet/card.blade.php',
            'hardware/tablet/class.blade.php',
            'hardware/tablet/sign.blade.php',
            'hardware/tablet/signing.blade.php',
            'kit/inPlace.blade.php',
            'kit/inPlaceGuests.blade.php',
            'kit/modalParts.blade.php',
            'kit/parts.blade.php',
            'kit/permissions.blade.php',
            'kit/registerMember.blade.php',
            'kit/registerParts.blade.php',
            'kit/shell.blade.php',
            'kit/sketch.blade.php',
            'kit/sketchParts.blade.php',
            'kit/sketches/memberHome.blade.php',
            'kit/sketches/visitorHome.blade.php',
            'kit/sketches/visitorPanel.blade.php',
            'kit/tour.blade.php',
            'portal/agreements/child.blade.php',
            'portal/agreements/sign.blade.php',
            'portal/classes/course.blade.php',
            'portal/classes/index.blade.php',
            'portal/documents/index.blade.php',
            'portal/home.blade.php',
            'portal/lists/show.blade.php',
            'portal/membership/cancel.blade.php',
            'portal/membership/people.blade.php',
            'portal/membership/planCharge.blade.php',
            'portal/membership/plans.blade.php',
            'portal/membership/review.blade.php',
            'portal/notifications/show.blade.php',
            'portal/notifications/texts.blade.php',
            'portal/onboarding/grant.blade.php',
            'portal/onboarding/index.blade.php',
            'portal/onboarding/person.blade.php',
            'portal/onboarding/row.blade.php',
            'portal/onboarding/waiting.blade.php',
            'portal/passkeys/made.blade.php',
            'portal/passkeys/make.blade.php',
            'portal/paymentProblem/banner.blade.php',
            'portal/payments/charge.blade.php',
            'portal/payments/membership.blade.php',
            'portal/payments/show.blade.php',
            'portal/profile/child.blade.php',
            'portal/profile/details.blade.php',
            'portal/profile/show.blade.php',
            'portal/referrals/show.blade.php',
            'portal/registrations/calendarFeed.blade.php',
            'portal/registrations/card.blade.php',
            'portal/registrations/earlierRow.blade.php',
            'portal/registrations/index.blade.php',
            'portal/secondFactors/codes.blade.php',
            'portal/secondFactors/setUp.blade.php',
            'portal/security/show.blade.php',
            'portal/signInSecurity/reauthenticated.blade.php',
            'portal/signInSecurity/reauthentication.blade.php',
            'portal/signInSecurity/reauthenticationLink.blade.php',
            'portal/signInSecurity/show.blade.php',
            'portal/store/buy.blade.php',
            'portal/store/charge.blade.php',
            'portal/store/item.blade.php',
            'portal/store/keep.blade.php',
            'portal/store/offers.blade.php',
            'portal/store/prices.blade.php',
            'portal/store/waitlist.blade.php',
            'portal/teaching/askToMove.blade.php',
            'portal/teaching/card.blade.php',
            'portal/teaching/courseText.blade.php',
            'portal/teaching/coursesNeedTeachers.blade.php',
            'portal/teaching/coursesYouTeach.blade.php',
            'portal/teaching/editCourseAct.blade.php',
            'portal/teaching/links.blade.php',
            'portal/teaching/linksAct.blade.php',
            'portal/teaching/messageAct.blade.php',
            'portal/teaching/needTeacher.blade.php',
            'portal/teaching/pay/show.blade.php',
            'portal/teaching/rosterChooser.blade.php',
            'portal/teaching/scanPanel.blade.php',
            'portal/teaching/schedule.blade.php',
            'public/donate/notHere.blade.php',
            'public/donate/purchase.blade.php',
            'public/donate/show.blade.php',
            'public/events/joinSide.blade.php',
            'public/events/memberSide.blade.php',
            'public/events/nonmemberSide.blade.php',
            'public/events/purchaseAgreement.blade.php',
            'public/events/toSign.blade.php',
            'public/events/waitlistButtons.blade.php',
            'public/join/agreement.blade.php',
            'public/join/notHere.blade.php',
            'public/join/plan.blade.php',
            'public/join/plans.blade.php',
            'public/join/purchase.blade.php',
            'public/links/pay.blade.php',
            'public/links/payNotWorking.blade.php',
            'public/lists/confirm.blade.php',
            'public/lists/joinCard.blade.php',
            'public/lists/manage.blade.php',
            'public/lists/notWorking.blade.php',
            'public/membershipInvitation/show.blade.php',
            'public/noShowAppeals/notWorking.blade.php',
            'public/noShowAppeals/show.blade.php',
            'public/registrations/confirmAddress.blade.php',
            'public/registrations/notWorking.blade.php',
            'public/registrations/pass.blade.php',
            'public/registrations/show.blade.php',
            'public/signing/body.blade.php',
            'public/waitlist/notWorking.blade.php',
            'public/waitlist/show.blade.php',
            'search/page.blade.php',
            'signIn/form.blade.php',
            'signIn/links/emailedLink.blade.php',
            'signIn/links/linkNotWorking.blade.php',
            'signIn/links/newPassword.blade.php',
            'signIn/links/reset.blade.php',
            'signIn/nothingToFinish.blade.php',
            'signIn/refused.blade.php',
            'signIn/secondFactor/step.blade.php',
            'signIn/secondFactor/stopped.blade.php',
            'signIn/signOutNotFinished.blade.php',
        ],
        'field' => [
            'admin/announcements/edit.blade.php',
            'admin/announcements/fields.blade.php',
            'admin/broadcasts/form.blade.php',
            'admin/broadcasts/placeRow.blade.php',
            'admin/broadcasts/send.blade.php',
            'admin/certifications/find.blade.php',
            'admin/certifications/form.blade.php',
            'admin/certifications/grant.blade.php',
            'admin/certifications/requirementForm.blade.php',
            'admin/certifications/requirementRow.blade.php',
            'admin/classDemand/accept.blade.php',
            'admin/classDemand/applications.blade.php',
            'admin/classDemand/close.blade.php',
            'admin/classDemand/offers.blade.php',
            'admin/classDemand/setCourse.blade.php',
            'admin/clients/form.blade.php',
            'admin/clients/registered.blade.php',
            'admin/closures/events.blade.php',
            'admin/courses/fields.blade.php',
            'admin/courses/findInstructor.blade.php',
            'admin/courses/pictureFields.blade.php',
            'admin/courses/rosterScopeFields.blade.php',
            'admin/courses/taxClassFields.blade.php',
            'admin/directorySyncs/form.blade.php',
            'admin/documents/addFile.blade.php',
            'admin/documents/audienceFields.blade.php',
            'admin/documents/carriedFields.blade.php',
            'admin/documents/expires.blade.php',
            'admin/documents/form.blade.php',
            'admin/documents/signAgain.blade.php',
            'admin/documents/signing.blade.php',
            'admin/events/addRegistration.blade.php',
            'admin/events/chooseInstructor.blade.php',
            'admin/events/correctTime.blade.php',
            'admin/events/edit.blade.php',
            'admin/events/facts.blade.php',
            'admin/events/findInstructor.blade.php',
            'admin/events/findRegistrant.blade.php',
            'admin/events/listings/card.blade.php',
            'admin/events/listings/choices.blade.php',
            'admin/events/listings/defaults.blade.php',
            'admin/events/meetingRow.blade.php',
            'admin/events/place.blade.php',
            'admin/events/rangeChoice.blade.php',
            'admin/events/registrations.blade.php',
            'admin/events/repeatFields.blade.php',
            'admin/hardware/credentialTypeTicks.blade.php',
            'admin/hardware/demonstration.blade.php',
            'admin/hardware/edit.blade.php',
            'admin/hardware/new.blade.php',
            'admin/hardware/update.blade.php',
            'admin/hardware/updateAll.blade.php',
            'admin/hardware/uploadRelease.blade.php',
            'admin/hooks/hookChoices.blade.php',
            'admin/hooks/secret.blade.php',
            'admin/imports/findPerson.blade.php',
            'admin/imports/unplacedActions.blade.php',
            'admin/instructorPay/approved.blade.php',
            'admin/instructorPay/fields.blade.php',
            'admin/instructorPay/recordPayment.blade.php',
            'admin/jobs/schedule.blade.php',
            'admin/keys/edit.blade.php',
            'admin/keys/every.blade.php',
            'admin/keys/made.blade.php',
            'admin/keys/networks.blade.php',
            'admin/keys/new.blade.php',
            'admin/limits/block.blade.php',
            'admin/limits/pause.blade.php',
            'admin/lists/findPerson.blade.php',
            'admin/lists/shared.blade.php',
            'admin/mailingLists/form.blade.php',
            'admin/memberships/assign.blade.php',
            'admin/memberships/planAreasFields.blade.php',
            'admin/memberships/planFields.blade.php',
            'admin/memberships/reviewPlanChange.blade.php',
            'admin/money/accounts/payout.blade.php',
            'admin/money/discountCodes/create.blade.php',
            'admin/money/invoices/adjust.blade.php',
            'admin/money/invoices/raiseLine.blade.php',
            'admin/money/invoices/recordPayment.blade.php',
            'admin/money/paymentSettings/index.blade.php',
            'admin/money/payments/outsideRefund.blade.php',
            'admin/money/payments/refund.blade.php',
            'admin/money/payments/settleCharge.blade.php',
            'admin/money/payments/settleRefund.blade.php',
            'admin/money/recovery/show.blade.php',
            'admin/money/taxes/editClass.blade.php',
            'admin/money/taxes/item.blade.php',
            'admin/money/taxes/lineType.blade.php',
            'admin/noShows/appeal.blade.php',
            'admin/noShows/endBlockFields.blade.php',
            'admin/noShows/show.blade.php',
            'admin/noShows/tables.blade.php',
            'admin/notifications/edit.blade.php',
            'admin/notifications/placeRow.blade.php',
            'admin/people/attachScan.blade.php',
            'admin/people/find.blade.php',
            'admin/people/identityCheck.blade.php',
            'admin/people/linkChatAccount.blade.php',
            'admin/people/merge.blade.php',
            'admin/people/paperSignature.blade.php',
            'admin/people/photoFields.blade.php',
            'admin/places/form.blade.php',
            'admin/places/retire.blade.php',
            'admin/plugins/sections/settingsFields.blade.php',
            'admin/profileFields/choices.blade.php',
            'admin/profileFields/create.blade.php',
            'admin/profileFields/visibility.blade.php',
            'admin/queues/placeRow.blade.php',
            'admin/queues/settings.blade.php',
            'admin/reports/newSchedule.blade.php',
            'admin/reports/show.blade.php',
            'admin/roles/change.blade.php',
            'admin/roles/fields.blade.php',
            'admin/roles/give.blade.php',
            'admin/roles/holdings.blade.php',
            'admin/roles/limitField.blade.php',
            'admin/roles/people.blade.php',
            'admin/sessions/index.blade.php',
            'admin/sessions/made.blade.php',
            'admin/settings/index.blade.php',
            'admin/settings/show.blade.php',
            'admin/shared/accessCardNumber.blade.php',
            'admin/shared/eventAccessFields.blade.php',
            'admin/shared/eventAccessUnlock.blade.php',
            'admin/shared/field.blade.php',
            'admin/shared/hoursRow.blade.php',
            'admin/shared/paperParts.blade.php',
            'admin/shared/profileFieldInput.blade.php',
            'admin/store/addPicture.blade.php',
            'admin/store/assign.blade.php',
            'admin/store/form.blade.php',
            'admin/store/includedRow.blade.php',
            'admin/store/priceRow.blade.php',
            'components/choices.blade.php',
            'components/confirm-dialog.blade.php',
            'components/discount-code.blade.php',
            'components/donation-line.blade.php',
            'components/list-bar.blade.php',
            'components/list-bar/choices.blade.php',
            'components/pay-with.blade.php',
            'components/permissions/all.blade.php',
            'components/permissions/box.blade.php',
            'components/permissions/row.blade.php',
            'components/permissions/single.blade.php',
            'components/permissions/toolbar.blade.php',
            'components/photo-field.blade.php',
            'components/roster/sheet.blade.php',
            'components/search-box.blade.php',
            'components/sign-in-form.blade.php',
            'events/completion.blade.php',
            'events/linkRow.blade.php',
            'hardware/setUp.blade.php',
            'hardware/tablet/class.blade.php',
            'hardware/tablet/sign.blade.php',
            'kit/inPlace.blade.php',
            'kit/inPlaceNote.blade.php',
            'kit/modalParts.blade.php',
            'kit/parts.blade.php',
            'kit/registerParts.blade.php',
            'kit/sampleForm.blade.php',
            'kit/sketches/visitorHome.blade.php',
            'kit/sketches/visitorPanel.blade.php',
            'kit/tour.blade.php',
            'portal/classes/times.blade.php',
            'portal/documents/index.blade.php',
            'portal/membership/addPerson.blade.php',
            'portal/membership/people.blade.php',
            'portal/noShows/appeal.blade.php',
            'portal/notifications/edit.blade.php',
            'portal/notifications/texts.blade.php',
            'portal/onboarding/emailLink.blade.php',
            'portal/onboarding/grant.blade.php',
            'portal/onboarding/identityCheck.blade.php',
            'portal/onboarding/index.blade.php',
            'portal/onboarding/paperSignature.blade.php',
            'portal/passkeys/make.blade.php',
            'portal/payments/show.blade.php',
            'portal/profile/detailsFields.blade.php',
            'portal/profile/photoFields.blade.php',
            'portal/referrals/show.blade.php',
            'portal/registrations/calendarFeed.blade.php',
            'portal/secondFactors/setUp.blade.php',
            'portal/security/made.blade.php',
            'portal/security/show.blade.php',
            'portal/shared/agreeBox.blade.php',
            'portal/shared/field.blade.php',
            'portal/signInSecurity/secretField.blade.php',
            'portal/signInSecurity/signInAddress.blade.php',
            'portal/store/item.blade.php',
            'portal/teaching/applyToTeach.blade.php',
            'portal/teaching/askToMove.blade.php',
            'portal/teaching/links.blade.php',
            'portal/teaching/pay/show.blade.php',
            'portal/teaching/schedule.blade.php',
            'public/donate/show.blade.php',
            'public/events/attendees.blade.php',
            'public/events/guestsField.blade.php',
            'public/events/nonmemberSide.blade.php',
            'public/events/purchaseField.blade.php',
            'public/lists/joinCard.blade.php',
            'public/lists/manage.blade.php',
            'public/membershipInvitation/show.blade.php',
            'public/noShowAppeals/show.blade.php',
            'public/waitlist/show.blade.php',
            'search/page.blade.php',
            'signIn/form.blade.php',
            'signIn/links/newPassword.blade.php',
            'signIn/links/reset.blade.php',
            'signIn/secondFactor/step.blade.php',
        ],
        'badge' => [
            'admin/accessRecords/index.blade.php',
            'admin/audit/index.blade.php',
            'admin/backups/index.blade.php',
            'admin/billingSwitch/index.blade.php',
            'admin/billingSwitch/shadowBilling.blade.php',
            'admin/certifications/index.blade.php',
            'admin/classDemand/demand.blade.php',
            'admin/closures/index.blade.php',
            'admin/closures/show.blade.php',
            'admin/courses/index.blade.php',
            'admin/courses/show.blade.php',
            'admin/directorySyncs/index.blade.php',
            'admin/documents/carriedFields.blade.php',
            'admin/documents/carriedList.blade.php',
            'admin/documents/head.blade.php',
            'admin/documents/index.blade.php',
            'admin/documents/show.blade.php',
            'admin/documents/versions.blade.php',
            'admin/events/accessLog.blade.php',
            'admin/events/classTime.blade.php',
            'admin/events/index.blade.php',
            'admin/events/listings/card.blade.php',
            'admin/events/show.blade.php',
            'admin/hardware/index.blade.php',
            'admin/home/index.blade.php',
            'admin/hooks/deliveries.blade.php',
            'admin/hooks/delivery.blade.php',
            'admin/hooks/incoming.blade.php',
            'admin/hooks/incomingOne.blade.php',
            'admin/hooks/subscription.blade.php',
            'admin/hooks/subscriptions.blade.php',
            'admin/imports/show.blade.php',
            'admin/imports/unplacedActions.blade.php',
            'admin/instructorPay/paid.blade.php',
            'admin/jobs/queue.blade.php',
            'admin/jobs/runs.blade.php',
            'admin/keys/show.blade.php',
            'admin/limits/checkout.blade.php',
            'admin/log/index.blade.php',
            'admin/money/accounts/payoutOrder.blade.php',
            'admin/money/billing/payer.blade.php',
            'admin/money/billing/renewals.blade.php',
            'admin/money/discountCodes/claimRows.blade.php',
            'admin/money/invoices/index.blade.php',
            'admin/money/invoices/show.blade.php',
            'admin/money/payments/charge.blade.php',
            'admin/money/payments/index.blade.php',
            'admin/money/payments/refundOrder.blade.php',
            'admin/money/payments/show.blade.php',
            'admin/money/payments/stuckCharges.blade.php',
            'admin/money/payments/stuckRefunds.blade.php',
            'admin/money/recovery/index.blade.php',
            'admin/money/recovery/show.blade.php',
            'admin/money/taxes/index.blade.php',
            'admin/noShows/tables.blade.php',
            'admin/people/accessCardsCard.blade.php',
            'admin/people/agreementsCard.blade.php',
            'admin/people/badgeCard.blade.php',
            'admin/people/channelsCard.blade.php',
            'admin/people/detailsCard.blade.php',
            'admin/people/head.blade.php',
            'admin/people/index.blade.php',
            'admin/people/messagesCard.blade.php',
            'admin/people/standing.blade.php',
            'admin/places/sessionsCard.blade.php',
            'admin/places/status.blade.php',
            'admin/plugins/index.blade.php',
            'admin/plugins/sections/importRuns.blade.php',
            'admin/plugins/show.blade.php',
            'admin/reports/schedules.blade.php',
            'admin/reports/show.blade.php',
            'admin/roles/index.blade.php',
            'admin/roles/review.blade.php',
            'admin/sessions/index.blade.php',
            'admin/settings/value.blade.php',
            'admin/store/index.blade.php',
            'admin/store/personCard.blade.php',
            'admin/store/recurringItem.blade.php',
            'admin/store/show.blade.php',
            'admin/system/migrations.blade.php',
            'admin/system/server.blade.php',
            'components/admin/key-client.blade.php',
            'components/admin/key-state.blade.php',
            'components/permissions/card.blade.php',
            'components/permissions/single.blade.php',
            'components/recurring.blade.php',
            'components/search/line.blade.php',
            'components/tabs.blade.php',
            'hardware/tablet/card.blade.php',
            'kit/parts.blade.php',
            'kit/registerParts.blade.php',
            'kit/sketchParts.blade.php',
            'portal/classes/index.blade.php',
            'portal/household/person.blade.php',
            'portal/membership/people.blade.php',
            'portal/onboarding/person.blade.php',
            'portal/onboarding/row.blade.php',
            'portal/profile/details.blade.php',
            'portal/registrations/child.blade.php',
            'portal/registrations/index.blade.php',
            'portal/security/show.blade.php',
            'portal/teaching/coursesNeedTeachers.blade.php',
            'portal/teaching/coursesYouTeach.blade.php',
            'portal/teaching/needTeacher.blade.php',
            'portal/teaching/pay/show.blade.php',
            'public/events/nonmemberSide.blade.php',
            'public/join/purchase.blade.php',
        ],
        'alert' => [
            'admin/backups/index.blade.php',
            'admin/certifications/grant.blade.php',
            'admin/certifications/permissionsReview.blade.php',
            'admin/clients/edit.blade.php',
            'admin/clients/form.blade.php',
            'admin/clients/registered.blade.php',
            'admin/clients/show.blade.php',
            'admin/courses/edit.blade.php',
            'admin/courses/show.blade.php',
            'admin/documents/form.blade.php',
            'admin/events/changeRequest.blade.php',
            'admin/events/doubleBooking.blade.php',
            'admin/events/edit.blade.php',
            'admin/events/show.blade.php',
            'admin/hardware/edit.blade.php',
            'admin/hooks/incoming.blade.php',
            'admin/hooks/secret.blade.php',
            'admin/imports/show.blade.php',
            'admin/keys/made.blade.php',
            'admin/keys/new.blade.php',
            'admin/keys/show.blade.php',
            'admin/mailingLists/show.blade.php',
            'admin/memberships/show.blade.php',
            'admin/money/accounts/payoutOrder.blade.php',
            'admin/money/billing/renewals.blade.php',
            'admin/money/disputes/show.blade.php',
            'admin/money/invoices/show.blade.php',
            'admin/money/payments/charge.blade.php',
            'admin/money/payments/outsideRefund.blade.php',
            'admin/money/payments/refund.blade.php',
            'admin/money/payments/refundOrder.blade.php',
            'admin/money/payments/show.blade.php',
            'admin/money/taxes/index.blade.php',
            'admin/people/editDetails.blade.php',
            'admin/people/importCard.blade.php',
            'admin/people/show.blade.php',
            'admin/places/form.blade.php',
            'admin/plugins/sections/problems.blade.php',
            'admin/plugins/show.blade.php',
            'admin/queues/settings.blade.php',
            'admin/reports/result.blade.php',
            'admin/reports/show.blade.php',
            'admin/searchEngine/index.blade.php',
            'admin/sessions/made.blade.php',
            'checkout/show.blade.php',
            'components/confirm-dialog.blade.php',
            'components/discount-code.blade.php',
            'components/sign-in-form.blade.php',
            'components/tour/offer.blade.php',
            'hardware/tablet/class.blade.php',
            'hardware/tablet/sign.blade.php',
            'kit/modalParts.blade.php',
            'kit/parts.blade.php',
            'portal/agreements/child.blade.php',
            'portal/agreements/sign.blade.php',
            'portal/classes/index.blade.php',
            'portal/home.blade.php',
            'portal/membership/planCharge.blade.php',
            'portal/passkeys/made.blade.php',
            'portal/paymentProblem/banner.blade.php',
            'portal/payments/charge.blade.php',
            'portal/profile/edit.blade.php',
            'portal/secondFactors/codes.blade.php',
            'portal/secondFactors/setUp.blade.php',
            'portal/security/made.blade.php',
            'portal/shell/offline.blade.php',
            'portal/signInSecurity/show.blade.php',
            'portal/signInSecurity/signInAddress.blade.php',
            'portal/store/charge.blade.php',
            'portal/teaching/card.blade.php',
            'portal/teaching/courseText.blade.php',
            'portal/teaching/links.blade.php',
            'public/donate/purchase.blade.php',
            'public/events/nonmemberSide.blade.php',
            'public/events/purchaseAgreement.blade.php',
            'public/events/walkInLine.blade.php',
            'public/join/purchase.blade.php',
            'search/group.blade.php',
            'search/results.blade.php',
            'signIn/form.blade.php',
            'signIn/links/anotherOpening.blade.php',
            'signIn/links/refusal.blade.php',
            'signIn/nothingToFinish.blade.php',
            'signIn/refused.blade.php',
            'signIn/secondFactor/step.blade.php',
            'signIn/secondFactor/stopped.blade.php',
            'signIn/signOutNotFinished.blade.php',
        ],
        'head' => [
            'admin/certifications/find.blade.php',
            'admin/courses/findInstructor.blade.php',
            'admin/events/findInstructor.blade.php',
            'admin/events/findRegistrant.blade.php',
            'admin/instructorPay/payment.blade.php',
            'admin/lists/findPerson.blade.php',
            'admin/people/find.blade.php',
            'admin/refused.blade.php',
            'admin/reports/views.blade.php',
            'confirm/again.blade.php',
            'confirm/nothing.blade.php',
            'confirm/sent.blade.php',
            'confirm/unreachable.blade.php',
            'confirmLink/elsewhere.blade.php',
            'confirmLink/notWorking.blade.php',
            'confirmLink/nothing.blade.php',
            'confirmLink/opened.blade.php',
            'confirmLink/refused.blade.php',
            'confirmLink/sent.blade.php',
            'devBar/call.blade.php',
            'devBar/callNotFound.blade.php',
            'errors/404.blade.php',
            'errors/419.blade.php',
            'errors/4xx.blade.php',
            'errors/5xx.blade.php',
            'errors/busy.blade.php',
            'errors/mayHaveGoneThrough.blade.php',
            'hardware/nothingToShow.blade.php',
            'hardware/tablet/class.blade.php',
            'hardware/tablet/sign.blade.php',
            'kit/inPlaceGuests.blade.php',
            'kit/sketch.blade.php',
            'kit/sketches/badge.blade.php',
            'portal/badge/show.blade.php',
            'portal/classes/course.blade.php',
            'portal/home.blade.php',
            'portal/refused.blade.php',
            'portal/shell/offline.blade.php',
            'portal/shell/updateBrowser.blade.php',
            'portal/teaching/rosterChooser.blade.php',
            'public/events/members.blade.php',
            'public/events/show.blade.php',
            'public/home.blade.php',
            'signIn/form.blade.php',
            'signIn/links/emailedLink.blade.php',
            'signIn/links/linkNotWorking.blade.php',
            'signIn/links/linkSent.blade.php',
            'signIn/links/newPassword.blade.php',
            'signIn/links/reset.blade.php',
            'signIn/nothingToFinish.blade.php',
            'signIn/refused.blade.php',
            'signIn/secondFactor/step.blade.php',
            'signIn/secondFactor/stopped.blade.php',
            'signIn/signOutNotFinished.blade.php',
        ],
        'buttonPlace' => [
            'admin/certifications/find.blade.php',
            'admin/closures/index.blade.php',
            'admin/courses/findInstructor.blade.php',
            'admin/directorySyncs/form.blade.php',
            'admin/documents/version.blade.php',
            'admin/events/attendance.blade.php',
            'admin/events/findInstructor.blade.php',
            'admin/events/findRegistrant.blade.php',
            'admin/home/index.blade.php',
            'admin/instructorPay/payment.blade.php',
            'admin/instructorPay/recordPayment.blade.php',
            'admin/instructorPay/void.blade.php',
            'admin/lists/findPerson.blade.php',
            'admin/memberships/show.blade.php',
            'admin/money/accounts/payoutOrder.blade.php',
            'admin/money/disputes/show.blade.php',
            'admin/money/invoices/show.blade.php',
            'admin/money/payments/refundOrder.blade.php',
            'admin/money/payments/show.blade.php',
            'admin/people/find.blade.php',
            'admin/refused.blade.php',
            'admin/reports/views.blade.php',
            'confirmLink/refused.blade.php',
            'devBar/call.blade.php',
            'kit/inPlace.blade.php',
            'kit/inPlaceGuests.blade.php',
            'kit/shell.blade.php',
            'kit/sketch.blade.php',
            'portal/classes/course.blade.php',
            'portal/membership/review.blade.php',
            'portal/notifications/texts.blade.php',
            'portal/onboarding/grant.blade.php',
            'portal/onboarding/person.blade.php',
            'portal/signInSecurity/show.blade.php',
            'portal/store/keep.blade.php',
            'portal/teaching/card.blade.php',
            'portal/teaching/courseText.blade.php',
            'portal/teaching/links.blade.php',
            'portal/teaching/rosterChooser.blade.php',
            'public/donate/show.blade.php',
            'public/join/plan.blade.php',
            'public/join/purchase.blade.php',
            'signIn/nothingToFinish.blade.php',
            'signIn/refused.blade.php',
            'signIn/secondFactor/stopped.blade.php',
            'signIn/signOutNotFinished.blade.php',
        ],
    ];

    /**
     * The component views that are the kit's own markup for a rule, by the rule.
     *
     * @var array<string, list<string>>
     */
    private const array KIT = [
        'notice' => ['components/notices.blade.php'],
        'button' => ['components/button.blade.php'],
        'field' => ['components/field.blade.php'],
        'badge' => ['components/status.blade.php'],
        'alert' => ['components/alert.blade.php', 'components/refusal.blade.php', 'components/notices.blade.php'],
        'head' => [],
        'buttonPlace' => [],
    ];

    /** The views and components that draw a done line of their own. */
    private const string NOTICE_DRAWERS = '/@include\(\s*[\'"]admin\.shared\.done[\'"]|<x-admin\.flash\b|<x-admin\.feedback\b|<x-admin-notices\b/';

    /**
     * The tags that hold a button where it may stand: a head, a card, a row, a tab and a form.
     *
     * @var list<string>
     */
    private const array PLACES = ['x-page-header', 'x-list-bar', 'x-card', 'tr', 'li', 'x-tabs', 'x-tab-panel', 'form', 'x-modal-page', 'x-confirm-action', 'x-repeater', 'x-table'];

    /**
     * The classes that make an element a place a button may stand.
     *
     * @var list<string>
     */
    private const array PLACE_CLASSES = ['mh-page-header', 'card', 'card-header', 'card-body', 'card-footer', 'card-actions', 'list-group-item', 'tab-pane'];

    /** A view's includes, each by the view's dotted name. */
    private const string INCLUDES = '/@include(?:If|When|Unless)?\(\s*(?:[^\'"()]*,\s*)?[\'"]([\w.-]+)[\'"]/';

    /** The elements that hold nothing, and so never hold a button. */
    private const string VOID = '/^(?:area|base|br|col|embed|hr|img|input|link|meta|source|track|wbr)$/';

    public function test_every_view_draws_through_the_kit_what_the_kit_draws(): void
    {
        $found = $this->walk(ViewMarkup::views(resource_path('views')));

        foreach (self::NOT_MOVED as $rule => $notMoved) {
            $sorted = $notMoved;
            sort($sorted);
            $this->assertSame($sorted, array_values(array_unique($notMoved)), "The list {$rule} of NOT_MOVED is in order, each view once.");
            $this->assertSame([], array_values(array_diff($found[$rule], $notMoved)), "Each of these breaks the rule {$rule}: draw it through the kit.");
            $this->assertSame([], array_values(array_diff($notMoved, $found[$rule])), "Each of these keeps the rule {$rule} now: take it out of NOT_MOVED.");
        }
    }

    public function test_the_check_finds_each_thing_drawn_by_hand_and_passes_the_kit(): void
    {
        $byHand = $this->walk(['byHand.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            <x-layouts.admin title="People">
                @include('admin.shared.done')
                <span class="badge bg-green">Active</span>
                <div class="alert alert-info" role="status">{{ $line }}</div>
                <button type="button" class="btn">Edit</button>
                <form method="post"><input type="text" name="name"><button>Save</button></form>
            </x-layouts.admin>
            BLADE)]);
        $kit = $this->walk(['kit.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            <x-layouts.admin title="People">
                {{-- <button class="btn badge alert">A comment is not read</button> --}}
                <x-page-header title="People"><x-slot:actions><a class="btn" href="{{ $add->href() }}">New person</a></x-slot:actions></x-page-header>
                <x-card title="Details" id="details"><x-status tone="success">Active</x-status><x-alert tone="info">A line</x-alert></x-card>
                <form method="post"><input type="hidden" name="_token"><x-field form="f" field="name" label="Name" /><button>Save</button></form>
            </x-layouts.admin>
            BLADE)]);

        foreach (['notice', 'button', 'field', 'badge', 'alert', 'head', 'buttonPlace'] as $rule) {
            $this->assertSame(['byHand.blade.php'], $byHand[$rule], "The view by hand breaks the rule {$rule}.");
        }
        $this->assertSame(['button' => ['kit.blade.php']], array_filter($kit), 'A view of the kit breaks only the rule of the button it still draws by hand.');
    }

    /**
     * The views that break each rule, each list in order.
     *
     * @param  array<string, string>  $views  The views, by path, their comments removed.
     * @return array<string, list<string>>
     */
    private function walk(array $views): array
    {
        $found = array_fill_keys(array_keys(self::NOT_MOVED), []);
        foreach ($views as $path => $blade) {
            $tags = ViewMarkup::tags($blade);
            $broken = [
                'notice' => preg_match(self::NOTICE_DRAWERS, $blade) === 1,
                'button' => false,
                'field' => false,
                'badge' => false,
                'alert' => false,
                'head' => false,
                'buttonPlace' => false,
            ];
            $page = false;
            $formPage = false;
            $headed = false;
            foreach ($tags as $tag) {
                if ($tag['closing']) {
                    continue;
                }
                $page = $page || str_starts_with($tag['name'], 'x-layouts.');
                $formPage = $formPage || $tag['name'] === 'x-modal-page';
                $headed = $headed || $tag['name'] === 'x-page-header';
                $classes = ViewMarkup::classes($tag['attributes']);
                $broken['notice'] = $broken['notice'] || ($tag['name'] !== 'x-refusal' && preg_match('/(?<![\w-])data-mh-notice(?![\w-])/', $tag['attributes']) === 1);
                $broken['button'] = $broken['button'] || $this->isHandButton($tag['name'], $tag['attributes'], $classes);
                $broken['field'] = $broken['field'] || $this->isHandField($tag['name'], $tag['attributes']);
                $broken['badge'] = $broken['badge'] || in_array('badge', $classes, true);
                $broken['alert'] = $broken['alert'] || in_array('alert', $classes, true);
            }
            $page = $page && ! str_starts_with($path, 'components/');
            $broken['head'] = $page && ! $formPage && ! $headed && ! $this->includesHead($blade, $views, 3);
            $broken['buttonPlace'] = $page && $this->buttonOutsideItsPlaces($tags);
            foreach ($broken as $rule => $breaks) {
                if ($breaks && ! in_array($path, self::KIT[$rule], true)) {
                    $found[$rule][] = $path;
                }
            }
        }

        return $found;
    }

    /**
     * Whether a view draws a page's head through a view it includes, to a depth.
     *
     * @param  string  $blade  The view's source.
     * @param  array<string, string>  $views  Every view, by path.
     * @param  int  $depth  How many includes deep to look.
     */
    private function includesHead(string $blade, array $views, int $depth): bool
    {
        preg_match_all(self::INCLUDES, $blade, $included);
        foreach ($included[1] as $name) {
            $view = $views[str_replace('.', '/', $name).'.blade.php'] ?? '';
            if (str_contains($view, '<x-page-header') || ($depth > 1 && $this->includesHead($view, $views, $depth - 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a tag is a button written by hand: a `<button>`, an element of the class btn, or an input
     * that sends a form.
     *
     * @param  string  $name  The tag's name.
     * @param  string  $attributes  Its attributes.
     * @param  list<string>  $classes  Its classes.
     */
    private function isHandButton(string $name, string $attributes, array $classes): bool
    {
        if ($name === 'button' || in_array('btn', $classes, true)) {
            return ! str_starts_with($name, 'x-');
        }
        $type = ViewMarkup::attribute($attributes, 'type');

        return $name === 'input' && $type !== null && in_array(strtolower($type['value']), ['submit', 'button', 'reset', 'image'], true);
    }

    /**
     * Whether a tag is a field written by hand: an input a person fills in, a select or a textarea.
     *
     * @param  string  $name  The tag's name.
     * @param  string  $attributes  Its attributes.
     */
    private function isHandField(string $name, string $attributes): bool
    {
        if ($name === 'select' || $name === 'textarea') {
            return true;
        }
        $type = ViewMarkup::attribute($attributes, 'type');

        return $name === 'input' && ! in_array(strtolower($type['value'] ?? 'text'), ['hidden', 'submit', 'button', 'reset', 'image'], true);
    }

    /**
     * Whether a page draws a button outside its head, a card, a row, a tab and a form.
     *
     * @param  list<array{name: string, attributes: string, closing: bool, selfClosing: bool, start: int, end: int}>  $tags  The page's tags.
     */
    private function buttonOutsideItsPlaces(array $tags): bool
    {
        /** @var list<array{string, bool}> $open The open elements, each with whether it is a place. */
        $open = [];
        foreach ($tags as $tag) {
            if ($tag['closing']) {
                for ($at = count($open) - 1; $at >= 0; $at--) {
                    if ($open[$at][0] === $tag['name']) {
                        $open = array_slice($open, 0, $at);
                        break;
                    }
                }

                continue;
            }
            $classes = ViewMarkup::classes($tag['attributes']);
            $button = $this->isHandButton($tag['name'], $tag['attributes'], $classes) || in_array($tag['name'], ['x-button', 'x-permitted-action', 'x-confirm-action'], true);
            if ($button && ! in_array(true, array_column($open, 1), true)) {
                return true;
            }
            if (! $tag['selfClosing'] && preg_match(self::VOID, $tag['name']) !== 1) {
                $open[] = [$tag['name'], in_array($tag['name'], self::PLACES, true) || array_intersect($classes, self::PLACE_CLASSES) !== []];
            }
        }

        return false;
    }
}
