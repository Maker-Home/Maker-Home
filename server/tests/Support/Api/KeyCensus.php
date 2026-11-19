<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Http\Middleware\NoKeyYet;

/**
 * The census of the places that do not yet serve a key that calls alone (docs/design.md PRM-14, API-22): each
 * place in the server's code that answers or throws because no person calls, with its operation, its file and
 * whose it is. `C2` and `D` are operations that will record a key as the one who did it; until each does, it
 * declares {@see NoKeyYet}, so a key alone is answered `noCredential` and never reaches
 * the place. A `fact` is a place no key reaches at all: no role gives the operation's permission, so no maker
 * holds it for every record and no key is given it (PRM-12); it declares nothing.
 *
 * The table only shrinks. The route walk fails an operation that declares the step and has no row, a row of
 * `C2` or `D` whose operation no longer declares it (the row goes when the operation records the key), a fact
 * whose permission a role gives, a file that is not there, and more rows of a type than {@see LIMITS} allows.
 */
final class KeyCensus
{
    /** @var list<array{string, string, string}> Each place: the operation, the file under server/, and `C2`, `D` or `fact`. */
    public const array ROWS = [
        ['acceptInstructorApplication', 'app/Http/Controllers/Api/InstructorApplications/AcceptInstructorApplication.php', 'D'],
        ['acceptTeachingOffer', 'app/Http/Controllers/Api/TeachingOffers/AcceptTeachingOffer.php', 'D'],
        ['acknowledgeNoShow', 'app/Http/Controllers/Api/Registrations/AcknowledgeNoShow.php', 'fact'],
        ['addDisputeNote', 'app/Http/Controllers/Api/PaymentReports/AddDisputeNote.php', 'D'],
        ['addHardware', 'app/Http/Controllers/Api/Hardware/AddHardware.php', 'D'],
        ['addMembershipPerson', 'app/Http/Controllers/Api/Memberships/AddMembershipPerson.php', 'D'],
        ['addQueueItemNote', 'app/Services/People/CallingPerson.php', 'fact'],
        ['addRecoveryCaseNote', 'app/Http/Controllers/Api/Recovery/AddRecoveryCaseNote.php', 'D'],
        ['appealNoShow', 'app/Http/Controllers/Api/NoShows/AppealNoShow.php', 'fact'],
        ['approveEventChangeRequest', 'app/Http/Controllers/Api/EventChangeRequests/ApproveEventChangeRequest.php', 'D'],
        ['approveInstructorEarning', 'app/Http/Controllers/Api/InstructorPay/ApproveInstructorEarning.php', 'D'],
        ['approveRegistrationBlock', 'app/Services/NoShows/DecidingAdmin.php', 'D'],
        ['assignMembership', 'app/Http/Controllers/Api/Memberships/AssignMembership.php', 'D'],
        ['assignMembership', 'app/Http/Controllers/Api/Memberships/AssignMembership.php', 'D'],
        ['blockAddress', 'app/Http/Controllers/Api/RateLimits/BlockAddress.php', 'D'],
        ['cancelEventRegistration', 'app/Http/Controllers/Api/Registrations/CancelEventRegistration.php', 'C2'],
        ['cancelMembership', 'app/Http/Controllers/Api/Memberships/CancelMembership.php', 'D'],
        ['cancelMembershipInvitation', 'app/Http/Controllers/Api/Memberships/CancelMembershipInvitation.php', 'D'],
        ['changeGivenRole', 'app/Services/Permissions/ActingPerson.php', 'D'],
        ['changeMembershipPlan', 'app/Http/Controllers/Api/Memberships/ChangeMembershipPlan.php', 'C2'],
        ['changeRole', 'app/Services/Permissions/ActingPerson.php', 'D'],
        ['changeSignInAddressForPerson', 'app/Services/People/CallingPerson.php', 'D'],
        ['chargeAccountNow', 'app/Http/Controllers/Api/Billing/ChargeAccountNow.php', 'C2'],
        ['clearRegistrationCompletion', 'app/Http/Controllers/Api/Registrations/ClearRegistrationCompletion.php', 'D'],
        ['closeRecoveryCase', 'app/Http/Controllers/Api/Recovery/CloseRecoveryCase.php', 'D'],
        ['confirmCreditPayout', 'app/Http/Controllers/Api/Ledger/ConfirmCreditPayout.php', 'D'],
        ['confirmRefundOrder', 'app/Http/Controllers/Api/PaymentReports/ConfirmRefundOrder.php', 'D'],
        ['correctInstructorEarning', 'app/Http/Controllers/Api/InstructorPay/CorrectInstructorEarning.php', 'D'],
        ['correctTimeEntry', 'app/Http/Controllers/Api/TimeEntries/CorrectTimeEntry.php', 'D'],
        ['createEventWalkInCode', 'app/Http/Controllers/Api/Registrations/CreateEventWalkInCode.php', 'fact'],
        ['createPersonSignatureRequest', 'app/Http/Controllers/Api/Registrations/CreatePersonSignatureRequest.php', 'C2'],
        ['createReportSchedule', 'app/Http/Controllers/Api/Reports/CreateReportSchedule.php', 'D'],
        ['createRole', 'app/Services/Permissions/ActingPerson.php', 'D'],
        ['createSignatureRequest', 'app/Http/Controllers/Api/Registrations/CreateSignatureRequest.php', 'D'],
        ['declareClosure', 'app/Http/Controllers/Api/Closures/DeclareClosure.php', 'D'],
        ['declineEventChangeRequest', 'app/Http/Controllers/Api/EventChangeRequests/DeclineEventChangeRequest.php', 'D'],
        ['declineInstructorApplication', 'app/Http/Controllers/Api/InstructorApplications/DeclineInstructorApplication.php', 'D'],
        ['declineNoShowAppeal', 'app/Services/NoShows/DecidingAdmin.php', 'D'],
        ['declineRegistrationBlock', 'app/Services/NoShows/DecidingAdmin.php', 'D'],
        ['declineTeachingOffer', 'app/Http/Controllers/Api/TeachingOffers/DeclineTeachingOffer.php', 'D'],
        ['endGivenRole', 'app/Services/Permissions/ActingPerson.php', 'D'],
        ['endMembership', 'app/Http/Controllers/Api/Memberships/EndMembership.php', 'D'],
        ['endRegistrationBlock', 'app/Services/NoShows/DecidingAdmin.php', 'D'],
        ['excuseNoShow', 'app/Services/NoShows/DecidingAdmin.php', 'D'],
        ['giveRole', 'app/Services/Permissions/ActingPerson.php', 'D'],
        ['holdRecoveryCase', 'app/Http/Controllers/Api/Recovery/HoldRecoveryCase.php', 'C2'],
        ['liftClosure', 'app/Http/Controllers/Api/Closures/LiftClosure.php', 'D'],
        ['orderCreditPayout', 'app/Http/Controllers/Api/Ledger/OrderCreditPayout.php', 'D'],
        ['orderRefund', 'app/Http/Controllers/Api/PaymentReports/OrderRefund.php', 'D'],
        ['payInvoiceWithSavedMethod', 'app/Http/Controllers/Api/Payments/PayInvoiceWithSavedMethod.php', 'D'],
        ['reactivateMembership', 'app/Http/Controllers/Api/Memberships/ReactivateMembership.php', 'D'],
        ['readCurrentToken', 'app/Http/Controllers/Api/SignIn/ReadCurrentToken.php', 'fact'],
        ['readEventChangeRequest', 'app/Http/Controllers/Api/EventChangeRequests/ReadEventChangeRequest.php', 'D'],
        ['recordIdentityCheck', 'app/Http/Controllers/Api/IdentityChecks/RecordIdentityCheck.php', 'D'],
        ['registerForEvent', 'app/Http/Controllers/Api/Registrations/RegisterForEvent.php', 'fact'],
        ['reinstatePerson', 'app/Services/People/CallingPerson.php', 'D'],
        ['releasePaymentCredit', 'app/Http/Controllers/Api/Ledger/ReleasePaymentCredit.php', 'D'],
        ['releaseQueueItem', 'app/Services/People/CallingPerson.php', 'fact'],
        ['releaseRecoveryCase', 'app/Http/Controllers/Api/Recovery/ReleaseRecoveryCase.php', 'C2'],
        ['removeMembershipPerson', 'app/Http/Controllers/Api/Memberships/RemoveMembershipPerson.php', 'D'],
        ['requestEventChange', 'app/Http/Controllers/Api/EventChangeRequests/RequestEventChange.php', 'fact'],
        ['requestReauthentication', 'app/Http/Controllers/Api/SignIn/RequestReauthentication.php', 'fact'],
        ['resetSecondFactor', 'app/Services/People/CallingPerson.php', 'D'],
        ['resumeRenewal', 'app/Http/Controllers/Api/Billing/ResumeRenewal.php', 'D'],
        ['retireRole', 'app/Services/Permissions/ActingPerson.php', 'D'],
        ['revokeCurrentToken', 'app/Http/Controllers/Api/SignIn/RevokeCurrentToken.php', 'fact'],
        ['scheduleClass', 'app/Http/Controllers/Api/Events/ScheduleClass.php', 'fact'],
        ['scheduleJob', 'app/Http/Controllers/Api/Jobs/ScheduleJob.php', 'D'],
        ['sendBlastTest', 'app/Http/Controllers/Api/Blasts/SendBlastTest.php', 'C2'],
        ['sendMembershipPersonSetUpLink', 'app/Http/Controllers/Api/Memberships/SendMembershipPersonSetUpLink.php', 'D'],
        ['sendNotificationTest', 'app/Http/Controllers/Api/Messages/SendNotificationTest.php', 'C2'],
        ['setRegistrationCompletion', 'app/Http/Controllers/Api/Registrations/SetRegistrationCompletion.php', 'D'],
        ['setSignatureScan', 'app/Http/Controllers/Api/Agreements/SetSignatureScan.php', 'D'],
        ['signAgreement', 'app/Http/Controllers/Api/Agreements/SignAgreement.php', 'fact'],
        ['startHardwareSetUp', 'app/Http/Controllers/Api/Hardware/StartHardwareSetUp.php', 'D'],
        ['submitEventAttendance', 'app/Http/Controllers/Api/Registrations/SubmitEventAttendance.php', 'D'],
        ['suspendPerson', 'app/Services/People/CallingPerson.php', 'D'],
        ['takeItem', 'app/Http/Controllers/Api/RecurringItems/TakeItem.php', 'fact'],
        ['takeQueueItem', 'app/Services/People/CallingPerson.php', 'fact'],
        ['withdrawEventChangeRequest', 'app/Http/Controllers/Api/EventChangeRequests/WithdrawEventChangeRequest.php', 'fact'],
        ['withdrawInstructorApplication', 'app/Http/Controllers/Api/InstructorApplications/WithdrawInstructorApplication.php', 'fact'],
        ['withdrawTeachingOffer', 'app/Http/Controllers/Api/TeachingOffers/WithdrawTeachingOffer.php', 'fact'],
    ];

    /** @var array<string, int> The most rows of each type the table may hold: as many as it held when it was written. */
    public const array LIMITS = ['C2' => 8, 'D' => 57, 'fact' => 17];

    /**
     * The operations that do not yet serve a key alone, each once.
     *
     * @return list<string>
     */
    public static function notYetServed(): array
    {
        return array_values(array_unique(array_map(static fn (array $row): string => $row[0], array_filter(self::ROWS, static fn (array $row): bool => $row[2] !== 'fact'))));
    }
}
