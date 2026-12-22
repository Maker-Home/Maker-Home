<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessRegistrations;
use App\Contracts\Access\CredentialResolver;
use App\Contracts\Activity\ActivitySource;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageReplyHandlers;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Sessions\RegisteredPeople;
use App\Contracts\Sessions\RegistrationDetails;
use App\Contracts\Sessions\RosterCounts;
use App\Contracts\Sessions\SessionAttendance;
use App\Contracts\Sessions\SessionEnding;
use App\Contracts\SettingsReader;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\People\PersonInclude;
use App\Enums\Pricing\ClaimingOrderType;
use App\Enums\Purchases\PurchaseType;
use App\Enums\Registrations\RegistrationInclude;
use App\Enums\Sessions\SessionInclude;
use App\Enums\SettingGroup;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Registrations\AnnounceAttendanceDue;
use App\Jobs\Registrations\CancelPrerequisitesNotPassed;
use App\Jobs\Registrations\OfferWaitlistSeats;
use App\Jobs\Registrations\RemindToSign;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Listeners\Registrations\CheckInOnceSigned;
use App\Listeners\Registrations\TellRegistrationsOfMovedSession;
use App\Models\Payments\Charge;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\EarnedCertification;
use App\Models\Registrations\NoShow;
use App\Models\Registrations\PricingLevelChangeCharge;
use App\Models\Registrations\PricingLevelChangePurchase;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Models\Registrations\SessionPass;
use App\Models\Registrations\SessionPurchase;
use App\Models\Registrations\SessionPurchaseSeat;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Registrations\SignatureRequest;
use App\Models\Registrations\WalkInCode;
use App\Services\Access\CredentialResolvers;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Notifications\MessageOrigins;
use App\Services\Registrations\AttendanceDue;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Services\Registrations\AttendanceDueNotices;
use App\Services\Registrations\AttendanceDueTaskList;
use App\Services\Registrations\AttendanceReader;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CertificationNotEarnedTaskList;
use App\Services\Registrations\CertificationsOnTheWay;
use App\Services\Registrations\CheckInCredentialTypeColumn;
use App\Services\Registrations\CheckInGuestsPresentColumn;
use App\Services\Registrations\CheckInPathResolver;
use App\Services\Registrations\CheckInRecordResource;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\CheckInScans;
use App\Services\Registrations\ComingRegistrations;
use App\Services\Registrations\Completions;
use App\Services\Registrations\EmailHints;
use App\Services\Registrations\HardwareSignatureRequests;
use App\Services\Registrations\InstructorsOfAttendanceDue;
use App\Services\Registrations\OnItsWayResources;
use App\Services\Registrations\PersonRegistrationsInclude;
use App\Services\Registrations\PersonSignatureRequestsInclude;
use App\Services\Registrations\PrerequisiteCancels;
use App\Services\Registrations\PrerequisiteWindows;
use App\Services\Registrations\PricingLevelChangePurchaseType;
use App\Services\Registrations\PricingLevelChangeRules;
use App\Services\Registrations\PricingLevelChanges;
use App\Services\Registrations\ProgramCompletionReader;
use App\Services\Registrations\RefundsNotMade;
use App\Services\Registrations\RefundsNotMadeTaskList;
use App\Services\Registrations\RegisteredPeopleReader;
use App\Services\Registrations\RegistrationAccessReader;
use App\Services\Registrations\RegistrationActivitySource;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Registrations\RegistrationDetailsReader;
use App\Services\Registrations\RegistrationFullRefundColumn;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\RegistrationMessageNotices;
use App\Services\Registrations\RegistrationMessageReadMarks;
use App\Services\Registrations\RegistrationMessages;
use App\Services\Registrations\RegistrationMessagesInclude;
use App\Services\Registrations\RegistrationNoShows;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\RegistrationPaidLines;
use App\Services\Registrations\RegistrationPathResolver;
use App\Services\Registrations\RegistrationQuotes;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RegistrationRecordResource;
use App\Services\Registrations\RegistrationReplies;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\Registrations;
use App\Services\Registrations\RegistrationSearch;
use App\Services\Registrations\RegistrationsInclude;
use App\Services\Registrations\RegistrationsReferenceHolder;
use App\Services\Registrations\RegistrationTermsReader;
use App\Services\Registrations\RosterAuthorization;
use App\Services\Registrations\SentToPersonColumn;
use App\Services\Registrations\SessionAccessRecordsInclude;
use App\Services\Registrations\SessionAttendanceReader;
use App\Services\Registrations\SessionCheckInTabletsInclude;
use App\Services\Registrations\SessionHolds;
use App\Services\Registrations\SessionPasses;
use App\Services\Registrations\SessionPassNotices;
use App\Services\Registrations\SessionPassResolver;
use App\Services\Registrations\SessionPassSentences;
use App\Services\Registrations\SessionPurchaseNotices;
use App\Services\Registrations\SessionPurchases;
use App\Services\Registrations\SessionPurchasesInclude;
use App\Services\Registrations\SessionPurchaseType;
use App\Services\Registrations\SessionSignatureRequestsInclude;
use App\Services\Registrations\SessionWaitlistEntriesInclude;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequestLinks;
use App\Services\Registrations\SignatureRequestNotices;
use App\Services\Registrations\SignatureRequestPathResolver;
use App\Services\Registrations\SignatureRequestReferenceHolder;
use App\Services\Registrations\SignatureRequestResources;
use App\Services\Registrations\SignatureRequests;
use App\Services\Registrations\SignReminders;
use App\Services\Registrations\WaitlistEntryRecordResource;
use App\Services\Registrations\WaitlistLinks;
use App\Services\Registrations\WaitlistNotices;
use App\Services\Registrations\WaitlistOpenings;
use App\Services\Registrations\WaitlistPathResolver;
use App\Services\Registrations\WaitlistReader;
use App\Services\Registrations\WaitlistReferenceHolder;
use App\Services\Registrations\WaitlistResources;
use App\Services\Registrations\Waitlists;
use App\Services\Registrations\WalkInCodeColumns;
use App\Services\Registrations\WalkInCodePathResolver;
use App\Services\Registrations\WalkInCodeReferenceHolder;
use App\Services\Registrations\WalkInCodeResources;
use App\Services\Registrations\WalkInCodes;
use App\Services\Registrations\WalkInCodesInclude;
use App\Services\Sessions\SessionMessageNotices;
use App\Support\Api\PathRecords;
use App\Support\Hooks\HookListeners;
use App\Support\Ledger\DueItem;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Sessions\AgeLineSettings;
use App\Support\Sessions\RosterType;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionEndings;
use App\Support\Sessions\SessionSettings;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\Sessions\WaitlistSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Registrations for sessions (docs/design.md EVT-3, EVT-6, EVT-7, AGE-6, MSG-2): who is registered for an
 * session, at what price, paid how, and canceled when.
 *
 * It fulfils the contract by which the calendar asks what sessions are to a person ({@see RegistrationDetails})
 * with {@see RegistrationDetailsReader}, and the contract by which the access decision reads registrations
 * ({@see AccessRegistrations}) with {@see RegistrationAccessReader}. It adds the session pass to the types of
 * credential, so a reader's check finds whose a pass is through the registry. It adds the registrations not canceled to the seats a session has
 * taken; registers a session's seat and its materials as things anyone may ask the price of, and the
 * handler that confirms a registration once its lines are paid, for the types `classSeat` and
 * `materialsFee`; and registers what follows a charge of the origin `registration`: a charge that
 * failed or was dropped cancels the registrations it was for. It answers whether a member's registration
 * still holds the use of a discount code its call claimed ({@see Registrations::claimingLive()}). It sells a seat at a session as a type of
 * purchase ({@see SessionPurchaseType}), and the difference a change of a registration to a dearer pricing level
 * costs ({@see PricingLevelChangePurchaseType}), adds the seats open purchases hold to those a session has taken, and
 * owns a registration's two single-purpose links, the one that manages it and the one that proves its
 * address. It resolves the path parameter
 * `registrationId`, and that of a check-in, `checkInId`, registers its holder of references to people for a merge, and declares the two
 * settings of a session's terms and its four notices. It listens to
 * `session.canceled`, to cancel every registration of the session with a full refund, and to `session.changed`,
 * to tell each registration of a move, and to `agreement.signed`, to check in a person who arrived waiting to
 * sign. It answers the events part how a session's roster stands in numbers ({@see RosterCounts}), and
 * which events hold attendance ({@see SessionAttendance}). It schedules the hourly job that tells the
 * instructors of a class whose attendance is due ({@see AnnounceAttendanceDue}), declares the setting of
 * how many days after a class that is, and the events role's task list of attendance due (EVT-24). It schedules
 * the job that reminds a person registered of what they still have to sign before a class, every ten
 * minutes ({@see RemindToSign}, AGR-5), and the hourly job that cancels each later registration whose
 * prerequisite class was not passed once its window to register for another class has passed
 * ({@see CancelPrerequisitesNotPassed}, CERT-5).
 */
final class RegistrationsServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the contracts of what events are to a person and of what access reads of registrations, and keep
     * the one registry of what ends with a class, which submitting its attendance asks.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SessionAccessRecordsInclude::class);
        $this->app->singleton(SessionCheckInTabletsInclude::class);
        $this->app->singleton(SessionWaitlistEntriesInclude::class);
        $this->app->singleton(SessionPurchasesInclude::class);
        $this->app->singleton(SessionEndings::class);
        $this->app->singleton(SessionEnding::class, SessionEndings::class);
        $this->app->singleton(RegistrationDetails::class, RegistrationDetailsReader::class);
        $this->app->singleton(AccessRegistrations::class, RegistrationAccessReader::class);
        $this->app->singleton(RosterCounts::class, AttendanceReader::class);
        $this->app->singleton(SessionAttendance::class, SessionAttendanceReader::class);
        $this->app->singleton(RegisteredPeople::class, RegisteredPeopleReader::class);
        // The handler of replies to a message's notice, given to a transport that receives replies (EVT-46).
        $this->app->singleton(MessageReplies::class, RegistrationReplies::class);
        $this->app->singleton(MessageReplyHandlers::class, RegistrationReplies::class);
        $this->app->singleton(CheckInCredentialTypeColumn::class);
        $this->app->singleton(CheckInGuestsPresentColumn::class);
        $this->app->singleton(SessionAttendanceReader::class);
        $this->app->singleton(WalkInCodeColumns::class);
        $this->app->singleton(RegistrationFullRefundColumn::class);
        $this->app->singleton(SentToPersonColumn::class);
        $this->app->singleton(AttendanceDue::class);
        $this->app->singleton(AttendanceDueAnnouncements::class);
        $this->app->singleton(AttendanceDueTaskList::class);
        $this->app->singleton(AttendanceReader::class);
        $this->app->singleton(AttendanceSubmissions::class);
        $this->app->singleton(CertificationNotEarnedTaskList::class);
        $this->app->singleton(CertificationsOnTheWay::class);
        $this->app->singleton(CheckInPathResolver::class);
        $this->app->singleton(CheckInScans::class);
        $this->app->singleton(CheckIns::class);
        $this->app->singleton(SessionPassNotices::class);
        $this->app->singleton(SessionPassResolver::class);
        $this->app->singleton(SessionPassSentences::class);
        $this->app->singleton(SessionPasses::class);
        $this->app->singleton(ComingRegistrations::class);
        $this->app->singleton(Completions::class);
        $this->app->singleton(ProgramCompletionReader::class);
        $this->app->singleton(EmailHints::class);
        $this->app->singleton(SessionHolds::class);
        $this->app->singleton(SessionPurchaseNotices::class);
        $this->app->singleton(SessionPurchaseType::class);
        $this->app->singleton(SessionPurchases::class);
        $this->app->singleton(RegistrationsInclude::class);
        $this->app->singleton(WalkInCodesInclude::class);
        $this->app->singleton(SessionSignatureRequestsInclude::class);
        $this->app->singleton(WalkInCodeResources::class);
        $this->app->singleton(WalkInCodePathResolver::class);
        $this->app->singleton(WalkInCodeReferenceHolder::class);
        $this->app->singleton(WalkInCodes::class);
        $this->app->singleton(HardwareSignatureRequests::class);
        $this->app->singleton(InstructorsOfAttendanceDue::class);
        $this->app->singleton(OnItsWayResources::class);
        $this->app->singleton(PersonRegistrationsInclude::class);
        $this->app->singleton(PersonSignatureRequestsInclude::class);
        $this->app->singleton(PrerequisiteCancels::class);
        $this->app->singleton(PrerequisiteWindows::class);
        $this->app->singleton(PricingLevelChangePurchaseType::class);
        $this->app->singleton(PricingLevelChangeRules::class);
        $this->app->singleton(PricingLevelChanges::class);
        $this->app->singleton(RefundsNotMade::class);
        $this->app->singleton(RefundsNotMadeTaskList::class);
        $this->app->singleton(RegisteredPeopleReader::class);
        $this->app->singleton(RegistrationAccessReader::class);
        $this->app->singleton(RegistrationActivitySource::class);
        $this->app->singleton(RegistrationAddressConfirmations::class);
        $this->app->singleton(RegistrationResources::class);
        $this->app->singleton(RegistrationChecks::class);
        $this->app->singleton(RegistrationDetailsReader::class);
        $this->app->singleton(RegistrationLinks::class);
        $this->app->singleton(RegistrationMessageNotices::class);
        $this->app->singleton(RegistrationMessageReadMarks::class);
        $this->app->singleton(RegistrationMessages::class);
        $this->app->singleton(RegistrationMessagesInclude::class);
        $this->app->singleton(RegistrationNoShows::class);
        $this->app->singleton(RegistrationNotices::class);
        $this->app->singleton(RegistrationPaidLines::class);
        $this->app->singleton(RegistrationPathResolver::class);
        $this->app->singleton(RegistrationQuotes::class);
        $this->app->singleton(RegistrationReader::class);
        $this->app->singleton(RegistrationReplies::class);
        $this->app->singleton(RegistrationSearch::class);
        $this->app->singleton(RegistrationTermsReader::class);
        $this->app->singleton(Registrations::class);
        $this->app->singleton(RegistrationsReferenceHolder::class);
        $this->app->singleton(RosterAuthorization::class);
        $this->app->singleton(SignReminders::class);
        $this->app->singleton(SignatureRequestResources::class);
        $this->app->singleton(SignatureRequestEmails::class);
        $this->app->singleton(SignatureRequestLinks::class);
        $this->app->singleton(SignatureRequestNotices::class);
        $this->app->singleton(SignatureRequestPathResolver::class);
        $this->app->singleton(SignatureRequestReferenceHolder::class);
        $this->app->singleton(SignatureRequests::class);
        $this->app->singleton(WaitlistResources::class);
        $this->app->singleton(WaitlistLinks::class);
        $this->app->singleton(WaitlistNotices::class);
        $this->app->singleton(WaitlistOpenings::class);
        $this->app->singleton(WaitlistPathResolver::class);
        $this->app->singleton(WaitlistReader::class);
        $this->app->singleton(WaitlistReferenceHolder::class);
        $this->app->singleton(Waitlists::class);
        $this->app->singleton(CheckInRecordResource::class);
        $this->app->singleton(RegistrationRecordResource::class);
        $this->app->singleton(WaitlistEntryRecordResource::class);
        $this->app->singleton(TellRegistrationsOfMovedSession::class);
    }

    /**
     * Register with the seats, the price quote, the ledger and the charger, and declare the part's path
     * parameter, holder, settings and notices, and the standard roster among the roster types.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A place on a waiting list is named by its person and its session, and a purchase's seats by its purchase.
        $recordNames->addNamedBy(SessionWaitlistEntry::class, $recordNames->joining(SessionWaitlistEntry::class, 'person_id', ' for ', 'session_id'));
        $recordNames->addNamedBy(SessionPurchaseSeat::class, $recordNames->byWayOf(SessionPurchaseSeat::class, 'session_purchase_id', 'purchase_id'));
        $recordNames->addThroughParent(CheckIn::class, EarnedCertification::class, NoShow::class, PricingLevelChangeCharge::class, PricingLevelChangePurchase::class, RegistrationMessage::class, SessionPass::class, SessionPurchase::class, SignatureRequest::class, WalkInCode::class);
        // A registration is named by its person and its session.
        $this->app->make(AuditRecordNames::class)->addNamedBy(Registration::class, $this->app->make(AuditRecordNames::class)->joining(Registration::class, 'person_id', ' for ', 'session_id'));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::Registrations, fn (): RecordInclude => $this->app->make(RegistrationsInclude::class));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::WalkInCodes, fn (): RecordInclude => $this->app->make(WalkInCodesInclude::class));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::SignatureRequests, fn (): RecordInclude => $this->app->make(SessionSignatureRequestsInclude::class));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Registrations, fn (): RecordInclude => $this->app->make(PersonRegistrationsInclude::class));
        $this->app->make(RosterTypes::class)->declare(new RosterType(RosterTypes::STANDARD, 'Standard roster'));
        $this->app->make(SeatsTaken::class)->add('registrations', fn (array $sessionKeys): array => $this->app->make(RegistrationReader::class)->seatsTaken($sessionKeys), 1);
        $this->app->make(SeatsTaken::class)->add('heldSeats', fn (array $sessionKeys): array => $this->app->make(SessionPurchases::class)->heldSeats($sessionKeys), 1);
        $this->app->make(SeatsTaken::class)->addByLevel('registrations', fn (array $sessionKeys): array => $this->app->make(RegistrationReader::class)->seatsTakenByLevel($sessionKeys));
        $this->app->make(SeatsTaken::class)->addByLevel('heldSeats', fn (array $sessionKeys): array => $this->app->make(SessionPurchases::class)->heldSeatsByLevel($sessionKeys));
        $this->app->make(SeatsTaken::class)->addByLevel(RegistrationChecks::WAITLIST_SEATS, fn (array $sessionKeys): array => $this->app->make(WaitlistReader::class)->seatsAskedByLevel($sessionKeys));
        $this->app->make(SeatsTaken::class)->add(RegistrationChecks::WAITLIST_SEATS, fn (array $sessionKeys): array => $this->app->make(WaitlistReader::class)->seatsAsked($sessionKeys), 2);
        $this->app->make(PurchaseTypes::class)->add(PurchaseType::SessionRegistration, fn (): SessionPurchaseType => $this->app->make(SessionPurchaseType::class));
        $this->app->make(SeatsTaken::class)->addByLevel(PricingLevelChanges::HELD_SEATS, fn (array $sessionKeys): array => $this->app->make(PricingLevelChanges::class)->heldSeatsByLevel($sessionKeys));
        $this->app->make(PurchaseTypes::class)->add(PurchaseType::SessionPricingLevelChange, fn (): PricingLevelChangePurchaseType => $this->app->make(PricingLevelChangePurchaseType::class));
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::SessionRegistration, fn (string $id): ?LinkSubject => $this->app->make(RegistrationLinks::class)->subject($id));
        $linkTypes = $this->app->make(SinglePurposeLinkTypes::class);
        $linkTypes->own(SinglePurposeLinkType::ManageRegistration, fn (string $id): bool => $this->app->make(RegistrationLinks::class)->manageStands($id));
        $linkTypes->own(SinglePurposeLinkType::ConfirmRegistrationAddress, fn (string $id): bool => $this->app->make(RegistrationLinks::class)->confirmAddressStands($id));
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::SessionWaitlistEntry, fn (string $id): ?LinkSubject => $this->app->make(WaitlistLinks::class)->subject($id));
        $linkTypes->own(SinglePurposeLinkType::WaitlistEntry, fn (string $id): bool => $this->app->make(WaitlistLinks::class)->stands($id));
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::SignatureRequest, fn (string $id): ?LinkSubject => $this->app->make(SignatureRequestLinks::class)->subject($id));
        $linkTypes->own(SinglePurposeLinkType::SignatureRequest, fn (string $id): bool => $this->app->make(SignatureRequestLinks::class)->stands($id));
        $things = $this->app->make(QuotableThings::class);
        $things->add(InvoiceLineType::ClassSeat, fn (QuoteAsk $ask): ?DueItem => $this->app->make(RegistrationQuotes::class)->seat($ask));
        $things->add(InvoiceLineType::MaterialsFee, fn (QuoteAsk $ask): ?DueItem => $this->app->make(RegistrationQuotes::class)->materials($ask));
        foreach ([InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RegistrationPaidLines::class));
        }
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::SessionRegistration, function (Charge $charge): void {
            $this->app->make(Registrations::class)->undoFailed($charge);
        });
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::SessionPricingLevelChange, function (Charge $charge): void {
            $this->app->make(PricingLevelChanges::class)->chargeEnded($charge);
        });
        $this->app->make(ClaimingOrders::class)->register(ClaimingOrderType::SessionRegistration, fn (array $references): array => $this->app->make(Registrations::class)->claimingLive($references));

        $this->app->make(CredentialResolvers::class)->add(AccessCredentialType::SessionPass, fn (): CredentialResolver => $this->app->make(SessionPassResolver::class));
        $this->app->make(PathRecords::class)->register('registrationId', fn (): PathRecordResolver => $this->app->make(RegistrationPathResolver::class));
        $this->app->make(PathRecords::class)->register('sessionWaitlistEntryId', fn (): PathRecordResolver => $this->app->make(WaitlistPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(RegistrationRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(RegistrationRecordResource::class));
        $this->app->make(PathRecords::class)->registerResource(WaitlistEntryRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(WaitlistEntryRecordResource::class));
        $this->app->make(PathRecords::class)->registerResource(CheckInRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(CheckInRecordResource::class));
        $this->app->make(PathRecords::class)->register('walkInCodeId', fn (): PathRecordResolver => $this->app->make(WalkInCodePathResolver::class));
        $this->app->make(PathRecords::class)->register('signatureRequestId', fn (): PathRecordResolver => $this->app->make(SignatureRequestPathResolver::class));
        $this->app->make(PathRecords::class)->register('checkInId', fn (): PathRecordResolver => $this->app->make(CheckInPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(WaitlistReferenceHolder::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(WalkInCodeReferenceHolder::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SignatureRequestReferenceHolder::class));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::SignatureRequests, fn (): RecordInclude => $this->app->make(PersonSignatureRequestsInclude::class));
        $this->app->make(RecordIncludes::class)->add(RegistrationInclude::Messages, fn (): RecordInclude => $this->app->make(RegistrationMessagesInclude::class));
        // Who wrote each delivery of a thread's message, Message the class's among them, for the one list of messages (MSG-8).
        $this->app->make(MessageOrigins::class)->add([RegistrationMessageNotices::FROM_STUDENT, RegistrationMessageNotices::FROM_INSTRUCTOR, SessionMessageNotices::KEY], fn (): MessageOriginReader => $this->app->make(RegistrationMessages::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Registration, fn (): ActivitySource => $this->app->make(RegistrationActivitySource::class));
        $this->app->make(SchedulableJobs::class)->register(OfferWaitlistSeats::class);
        $this->app->make(SchedulableJobs::class)->register(AnnounceAttendanceDue::class);
        $this->app->make(SchedulableJobs::class)->register(RemindToSign::class);
        $this->app->make(SchedulableJobs::class)->register(CancelPrerequisitesNotPassed::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(OfferWaitlistSeats::class)->name(OfferWaitlistSeats::key())->everyMinute();
            $schedule->job(AnnounceAttendanceDue::class)->name(AnnounceAttendanceDue::key())->hourly();
            $schedule->job(RemindToSign::class)->name(RemindToSign::key())->everyTenMinutes();
            $schedule->job(CancelPrerequisitesNotPassed::class)->name(CancelPrerequisitesNotPassed::key())->hourly();
        });
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(RegistrationsReferenceHolder::class));

        $settings = $this->app->make(SettingDeclarations::class);
        foreach ([...SessionTermsSettings::declarations(), ...RegistrationSettings::declarations(), ...WaitlistSettings::declarations(), ...AgeLineSettings::declarations()] as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(SessionTermsSettings::CANCEL_HOURS_BEFORE, SettingChecks::atLeast(0));
        $checks->add(SessionTermsSettings::CANCELLATION_FEE_PERCENT, SettingChecks::between(0, 100));
        $checks->add(SessionTermsSettings::REGISTRATION_CLOSES_HOURS_BEFORE, SettingChecks::atLeast(0));
        $checks->add(SessionTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE, SettingChecks::between(SessionTermsSettings::NO_PRICING_LEVEL_CHANGE, SessionTermsSettings::MOST_PRICING_LEVEL_CHANGE_HOURS));
        $checks->add(RegistrationSettings::SEAT_HOLD_SECONDS, SettingChecks::atLeast(60));
        $checks->add(RegistrationSettings::FREE_SEATS_PER_ADDRESS, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::SEATS_HELD_PER_ADDRESS, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::HOLDS_LAPSED_PER_ADDRESS, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::WAITLIST_OFFER_SECONDS, SettingChecks::atLeast(60));
        $checks->add(RegistrationSettings::WAITLIST_TOGETHER_SECONDS, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::WAITLIST_REMINDER_SECONDS, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::WAITLIST_ENTRIES_PER_ADDRESS, SettingChecks::atLeast(1));
        // Checked against the days instructors reach a class as stored, under one lock both writers take first.
        $checks->add(RegistrationSettings::ATTENDANCE_DUE_DAYS, fn (string|int|bool|array $value): ?string => RegistrationSettings::attendanceDueDaysProblem($value, fn (): int => $this->app->make(SettingsReader::class)->storedInteger(SessionSettings::INSTRUCTOR_DAYS_AFTER_END)));
        $checks->lockFirst(RegistrationSettings::ATTENDANCE_DUE_DAYS, SessionSettings::ATTENDANCE_DAYS_LOCK);
        $checks->add(RegistrationSettings::WALK_IN_CODE_SECONDS, SettingChecks::atLeast(60));
        $checks->add(RegistrationSettings::SIGNATURE_REQUEST_CODE_SECONDS, SettingChecks::atLeast(RegistrationSettings::LEAST_SIGNATURE_REQUEST_CODE_SECONDS));
        $checks->add(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::MESSAGE_DAYS_AFTER_END, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::MESSAGES_PER_EVENT_PER_HOUR, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR, SettingChecks::atLeast(1));
        $checks->add(RegistrationSettings::PREREQUISITE_WINDOW_HOURS, SettingChecks::atLeast(0));
        $checks->add(RegistrationSettings::SIGN_REMINDER_SECONDS, SettingChecks::atLeast(RegistrationSettings::LEAST_SIGN_REMINDER_SECONDS));
        $checks->add(WaitlistSettings::MODE, WaitlistSettings::modeProblem(...));
        $checks->add(WaitlistSettings::WINDOW_MINUTES, SettingChecks::atLeast(0));
        $checks->add(AgeLineSettings::DEFAULT_LINES, AgeLineSettings::linesProblem(...));
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(CancelRegistrationsOfCanceledSession::HOOK, CancelRegistrationsOfCanceledSession::class);
        $listeners->listen(TellRegistrationsOfMovedSession::HOOK, TellRegistrationsOfMovedSession::class);
        $listeners->listen(CheckInOnceSigned::HOOK, CheckInOnceSigned::class);
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::CertificationNotEarned, 'Certification not earned', [TaskListKey::CertificationNotEarned->startingRole()], fn (): TaskListReader => $this->app->make(CertificationNotEarnedTaskList::class)));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::AttendanceDue, 'Attendance due', [TaskListKey::AttendanceDue->startingRole()], fn (): TaskListReader => $this->app->make(AttendanceDueTaskList::class)));
        $this->app->make(TaskListDeclarations::class)->addReader(TaskListKey::PaymentsWithNoMember, fn (): TaskListReader => $this->app->make(RefundsNotMadeTaskList::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...RegistrationNotices::entries(), ...SessionPurchaseNotices::entries(), ...WaitlistNotices::entries(), ...SignatureRequestNotices::entries(), ...SessionPassNotices::entries(), ...AttendanceDueNotices::entries(), ...RegistrationMessageNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(RecordIncludes::class)->add(SessionInclude::Purchases, fn (): RecordInclude => $this->app->make(SessionPurchasesInclude::class));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::WaitlistEntries, fn (): RecordInclude => $this->app->make(SessionWaitlistEntriesInclude::class));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::CheckInTablets, fn (): RecordInclude => $this->app->make(SessionCheckInTabletsInclude::class));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::AccessRecords, fn (): RecordInclude => $this->app->make(SessionAccessRecordsInclude::class));
    }
}
