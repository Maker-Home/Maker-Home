<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Enums\RefusalType;

/**
 * The refusal codes (docs/design.md API-3, API-10): the catalogue `x-catalogues.refusalCodes`.
 *
 * Every refusal the API answers carries one of these, and its type, and so its status, follows from the
 * code: one code always leaves with one status.
 */
enum RefusalCode: string
{
    /** The request does not match this specification. fields names what is at fault. */
    case Malformed = 'malformed';

    /** No credential was sent, or it is unknown, ended or run out. */
    case NoCredential = 'noCredential';

    /**
     * The caller does not hold the permission the operation requires, or a record it names, which may not
     * exist. devMessage names the permission (PRM-8).
     */
    case PermissionMissing = 'permissionMissing';

    /** The token's scope does not include the operation (API-24). */
    case ScopeExcludes = 'scopeExcludes';

    /**
     * The role's powers are not live: the second factor is not set up, or was last proven too long ago
     * (SEC-2, SEC-21). A client sends the person to the address `x-signInPages.secondFactorAgain` gives.
     */
    case SecondFactorNeeded = 'secondFactorNeeded';

    /** The operation asks for a reauthentication and the token carries none that counts (SEC-59). */
    case ReauthenticationNeeded = 'reauthenticationNeeded';

    /** The record does not exist, for a caller permitted to reach it (SEC-10). */
    case NotFound = 'notFound';

    /** The caller is over a rate limit. Retry-After gives the time to wait (SEC-7). */
    case OverLimit = 'overLimit';

    /** The caller's address is blocked (SEC-7). */
    case AddressBlocked = 'addressBlocked';

    /** The request is larger than the limit for one request (SEC-17). */
    case RequestTooLarge = 'requestTooLarge';

    /** The Idempotency-Key was used before with a different request. */
    case IdempotencyKeyReused = 'idempotencyKeyReused';

    /** A request with this Idempotency-Key is still being answered. Try again shortly. */
    case IdempotencyKeyInFlight = 'idempotencyKeyInFlight';

    /** Something failed that should not have. The request id names it in the log (LOG-2). */
    case Unexpected = 'unexpected';

    /** The server cannot answer now. Try again shortly. */
    case Unavailable = 'unavailable';

    /** The operation named asks for no reauthentication. */
    case NoReauthenticationAsked = 'noReauthenticationAsked';

    /** The address to return to is not one the client registered exactly (API-14). */
    case ReturnAddressRefused = 'returnAddressRefused';

    /** A record named in the body does not exist, or is not the caller's. */
    case UnknownReference = 'unknownReference';

    /**
     * The import source is still in charge of this record. It is read-only here until that changes
     * (MIG-25).
     */
    case InChargeElsewhere = 'inChargeElsewhere';

    /** The two records named are one record. */
    case SameRecord = 'sameRecord';

    /** One of the records has a sign-in, so the merge belongs to the other operation (MEM-14). */
    case SignInOnRecord = 'signInOnRecord';

    /**
     * The person holds an admin permission, through a role or a certification, so the change belongs to a
     * system admin (MEM-21), as does a merge of a record that holds one (PRM-7, MEM-14).
     */
    case RoleHolder = 'roleHolder';

    /** A person does not reset their own second factor. Another system admin does (SEC-61). */
    case OwnSecondFactor = 'ownSecondFactor';

    /** A person cannot change their own roles (PRM-7). */
    case OwnRoles = 'ownRoles';

    /** The last system admin cannot be removed (PRM-7). */
    case LastSystemAdmin = 'lastSystemAdmin';

    /** The role is still given to someone. */
    case RoleStillHeld = 'roleStillHeld';

    /** The system sends notices to this starting role, the board's, so it is not retired (R211). */
    case NoticesGoToRole = 'noticesGoToRole';

    /** The person holds the role already, until another time: its end is changed instead (PRM-6). */
    case RoleAlreadyHeld = 'roleAlreadyHeld';

    /** A guardian is an adult. */
    case GuardianNotAdult = 'guardianNotAdult';

    /**
     * A guardian is on record only for a person under 18, and a parent's or guardian's part of a signature
     * is signed only for one (AGR-8).
     */
    case NotUnder18 = 'notUnder18';

    /** The maker cannot give a key a permission they do not hold (PRM-12). */
    case PermissionNotHeld = 'permissionNotHeld';

    /** This needs the permission to export personal data (REP-7). */
    case ExportPermissionNeeded = 'exportPermissionNeeded';

    /** The plugin was built for another version of its interface (INT-12). */
    case InterfaceVersionMismatch = 'interfaceVersionMismatch';

    /** Something still depends on the plugin (INT-15). */
    case StillDependedOn = 'stillDependedOn';

    /**
     * This is a developer's machine, and the plugin reaches an outside system: a developer's machine
     * runs on fake plugins (OPS-6).
     */
    case RealSystemInDevelopment = 'realSystemInDevelopment';

    /**
     * The address is not one the server may call: it is not HTTPS, or it resolves to a private, loopback
     * or link-local address (SEC-65).
     */
    case AddressRefused = 'addressRefused';

    /**
     * The job does not declare itself schedulable, or the parameters are not what it declares (OPS-12).
     */
    case NotSchedulable = 'notSchedulable';

    /**
     * Another holds what was asked for: a tablet in use at another class (HW-11), or hardware that already
     * has a working key (HW-4).
     */
    case TakenByAnother = 'takenByAnother';

    /** The person a task is assigned to holds none of the task list's roles, or is suspended (QUE-2). */
    case PersonDoesNotWorkTaskList = 'personDoesNotWorkTaskList';

    /** The task list's tasks leave when their fact changes, so none is resolved by a person (QUE-2). */
    case TaskLeavesByFact = 'taskLeavesByFact';

    /** Only a failed item is tried again or given up. */
    case NotFailed = 'notFailed';

    /** An import run from that source is still going. */
    case RunInProgress = 'runInProgress';

    /** An incremental run was asked for before any full run of the source finished for real. Start a full run first (MIG-6). */
    case FullRunNeeded = 'fullRunNeeded';

    /** The caller has no working address on a channel that carries the version of the wording asked for. */
    case NoWorkingChannel = 'noWorkingChannel';

    /** The setting is not a structured one and cannot be patched in place. */
    case NotStructured = 'notStructured';

    /** The range holds the caller's own address. Send confirmOwnAddress to block it anyway. */
    case OwnAddress = 'ownAddress';

    /** The person is already in another household. */
    case HouseholdConflict = 'householdConflict';

    /** Nobody does this to their own record: another person does (PRM-7, PRM-10). */
    case OwnRecord = 'ownRecord';

    /** The two records hold different dates of birth. Correct one of them, then merge (MEM-14, R74). */
    case DateOfBirthConflict = 'dateOfBirthConflict';

    /**
     * The person's date of birth is on record, so their age is worked out from it and no age is saved in
     * its place (AGE-1, AGR-8).
     */
    case DateOfBirthOnRecord = 'dateOfBirthOnRecord';

    /** The person is suspended already, and the suspension that holds stays as it is (MEM-10, R77). */
    case AlreadySuspended = 'alreadySuspended';

    /** The affiliation was ended already, or has expired, and stays as it is (MEM-23). */
    case AlreadyEnded = 'alreadyEnded';

    /** The affiliation type was retired already, and stays as it is (MEM-23). */
    case AlreadyRetired = 'alreadyRetired';

    /** There is an affiliation type of that name already, in any case (MEM-23). */
    case NameTaken = 'nameTaken';

    /** The chat account is tied to another person already (SLK-2, R78). */
    case ChatAccountTaken = 'chatAccountTaken';

    /** The person has no second factor set up, so there is nothing to reset (SEC-61). */
    case NoSecondFactor = 'noSecondFactor';

    /** A membership's end moves earlier, never later: it ended already, or the day asked is after the end it has (MEM-11). */
    case EndOnlyEarlier = 'endOnlyEarlier';

    /** The chat plugin is off, after it was on, and takes no new chat account or directory sync (INT-15, R212). */
    case ChatTransportOff = 'chatTransportOff';

    /** The person changed their own sign-in address, and its undo can still be pressed from the old address: their own further change waits until that time ends (MEM-21, R241). */
    case UndoPending = 'undoPending';

    /**
     * A notice the system sends to a starting role, such as the board's, keeps every parameter its
     * default wording names, so it cannot be reworded to say nothing of the act it tells (D127, NTF-5).
     * fields names the wording at fault and the parameters it leaves out.
     */
    case WordingDropsParameter = 'wordingDropsParameter';

    /** The setting is kept by key, one entry at a time, so it is changed in place with changeSetting and never replaced whole (R244). */
    case KeyedSetting = 'keyedSetting';

    // The checkout guard part.

    /** Checkout is paused for now, while too many attempts are failing. Try again later (SEC-12). */
    case CheckoutPaused = 'checkoutPaused';

    /** A challenge must be answered before this checkout can start (SEC-15). */
    case ChallengeNeeded = 'challengeNeeded';

    // The pricing part.

    /** The price cannot be worked out now, so nothing is charged. Try again shortly (INT-10). */
    case PriceUnavailable = 'priceUnavailable';

    /** The discount code is unknown, used up, over or not for this caller (PAY-17). */
    case CodeRefused = 'codeRefused';

    /** The amount is not in the currency the organization charges in. */
    case CurrencyRefused = 'currencyRefused';

    /** A tax class is taxed once it holds a rate: add the rate first, which may start on a later day (PAY-66, D103). */
    case TaxRateNeeded = 'taxRateNeeded';

    /** The discount code is one there is already: choose another (PAY-17). */
    case CodeTaken = 'codeTaken';

    // The payments part.

    /** A payment method is saved already: it is replaced, not added to (PAY-46). */
    case MethodAlreadySaved = 'methodAlreadySaved';

    /** There is no saved payment method to charge (PAY-3). */
    case NoSavedMethod = 'noSavedMethod';

    /** That payment plugin is not offered for this (PAY-4, INT-15). */
    case PluginNotOffered = 'pluginNotOffered';

    /** Nothing is owed on this, so there is nothing to pay. */
    case NothingOwed = 'nothingOwed';

    /** The charge is still being settled by the system, so it is not settled by hand (PAY-16). */
    case ChargeNotStuck = 'chargeNotStuck';

    // The payment reports part.

    /** The refund is more than what is left of the payment to refund (PAY-10). */
    case RefundTooLarge = 'refundTooLarge';

    /** The payment plugin cannot refund part of this payment, only the whole of it (PAY-10). */
    case PartRefundNotOffered = 'partRefundNotOffered';

    /** The refund was ordered too long ago to be confirmed, and is ordered again (PAY-10, SEC-59). */
    case RefundOrderLapsed = 'refundOrderLapsed';

    /** The refund is still being settled by the system, so it is not settled by hand (PAY-10, PAY-16). */
    case RefundNotStuck = 'refundNotStuck';

    /** The payment was not taken through a payment plugin here, so it is not given back through one (PAY-10, PAY-50). */
    case NotRefundableHere = 'notRefundableHere';

    /** The paid-through day moves back only with a refund of the whole of a term's dues (PAY-10, R567). */
    case PaidThroughStays = 'paidThroughStays';

    // The sign-in part.

    /** The link is unknown, used or run out, or what it was for no longer stands (SEC-32). */
    case LinkRefused = 'linkRefused';

    // The agreements part.

    /** That version of the agreement is no longer the current one: sign the current one (AGR-1). */
    case VersionNotCurrent = 'versionNotCurrent';

    /** A person under 18 signs with a guardian on record (AGR-8). */
    case GuardianNeeded = 'guardianNeeded';

    /**
     * The person is under 18, so both they and a parent or guardian sign, and the signature does not say
     * whose part it is. Names the field `signer` (AGR-8).
     */
    case SignerNeeded = 'signerNeeded';

    /**
     * No age of the person is on record, neither a date of birth nor an age saved, so it is not known
     * whether a parent or guardian signs with them: their age is saved first (AGR-8, MEM-22).
     */
    case AgeNeeded = 'ageNeeded';

    /**
     * The signature takes no scan: it has its scan already, which is never replaced, or it was not
     * signed on paper (AGR-7).
     */
    case ScanNotTaken = 'scanNotTaken';

    /** An agreement this needs has not been signed (MEM-4, MEM-12). */
    case AgreementNeeded = 'agreementNeeded';

    /** The event takes no guests, or not that many: only one registered for here, with nothing to pay, no agreements asked, no certification required, and open to every age alone, takes them (R569). */
    case GuestsNotAllowed = 'guestsNotAllowed';

    // The services part.

    /** No unit of the service is free. A place in the wait for one can be taken (SVC-10). */
    case NoUnitFree = 'noUnitFree';

    /** The offer of a unit ran out, and it was passed on (SVC-10). */
    case OfferRanOut = 'offerRanOut';

    /** Another unit of the service that is not retired has that number already (SVC-1). */
    case UnitNumberTaken = 'unitNumberTaken';

    /** The unit is held, so it is not retired until it is given up and found empty (SVC-8, SVC-12). */
    case UnitHeld = 'unitHeld';

    /** The service hands out no numbered units, so it has none to add (SVC-1). */
    case ItemNotNumbered = 'itemNotNumbered';

    /** A unit of the service is free, so it is taken at once and there is no waitlist to join (SVC-10). */
    case ItemNotFull = 'itemNotFull';

    /** The item has as many pictures as an item may have. Remove one first (SVC-1). */
    case ItemPictureLimitReached = 'itemPictureLimitReached';

    /** No holding holds the unit, so it is free already and there is nothing to find empty (SVC-8). */
    case UnitNotHeld = 'unitNotHeld';

    /** The unit's holding is active or in grace, so the unit is found empty only once it has ended or expired (SVC-8). */
    case RecurringItemStillRuns = 'recurringItemStillRuns';

    /** The holding was undone, asked to end, or its unit was found empty, so it is not renewed; the item is taken again from the Store (SVC-4, SVC-8). */
    case RecurringItemEnded = 'recurringItemEnded';

    /** The holding is of a donation, which is not renewed; the person gives again from the Store (SVC-4, PAY-18). */
    case RecurringItemNotRenewable = 'recurringItemNotRenewable';

    /** The item is no longer offered at that price, or no longer to anyone, so nothing is charged for it. Start again from the Store (POR-20). */
    case ItemNotOffered = 'itemNotOffered';

    // The reports part.

    /** The person has a saved view of that report under that name already (REP-3). */
    case SavedViewNameTaken = 'savedViewNameTaken';

    /** The run found more rows than one run keeps, so it is not exported; a narrower run is (REP-3). */
    case RunTruncated = 'runTruncated';

    // The membership changes part.

    /** This is for a person in good standing (SVC-5, DIR-2). */
    case NotInGoodStanding = 'notInGoodStanding';

    /** The plan covers no more people (MEM-2, MEM-3). */
    case HouseholdFull = 'householdFull';

    /** A change of plan is waiting to take effect already (MEM-7). */
    case PlanChangeWaiting = 'planChangeWaiting';

    /** It is assigned already: to this person, or to another (SVC-12). */
    case AlreadyAssigned = 'alreadyAssigned';

    // The pages part.

    /** The page is for an audience the caller is not in (CNT-2). */
    case AudienceExcludes = 'audienceExcludes';

    /** The file is of a type or a size that is not taken (CNT-3). */
    case FileRefused = 'fileRefused';

    /** The document is retired, so it is changed no more and takes no file (CNT-4). */
    case DocumentRetired = 'documentRetired';

    /** A version given as a PDF is taken only by a document that must be signed, an agreement (AGR-1, CNT-7). */
    case DocumentNotAgreement = 'documentNotAgreement';

    /**
     * The document stands at a version given as a PDF, which only an agreement takes, so it is not made one that
     * need not be signed until a text version follows (CNT-7, AGR-1).
     */
    case DocumentIsPdf = 'documentIsPdf';

    /** The document is a link, which is never signed and holds no file (CNT-7). */
    case DocumentIsLink = 'documentIsLink';

    /**
     * The document is not retired while something still asks it: it holds memberships, or a certification or
     * an area requires it (CNT-7, MEM-6, AGR-4, ACC-30).
     */
    case DocumentInUse = 'documentInUse';

    /** The version is the one the document stands at, which is never deleted: a new version is published first (AGR-1). */
    case DocumentVersionCurrent = 'documentVersionCurrent';

    /** Someone has signed the version, whatever has become of the signature since, so it is kept (AGR-1, AGR-2). */
    case DocumentVersionSigned = 'documentVersionSigned';

    // The notifications part.

    /** The person has no channel this can be sent by (NTF-6). */
    case ChannelNeeded = 'channelNeeded';

    /** The person has not given consent to be sent this by text (MSG-9). */
    case ConsentNeeded = 'consentNeeded';

    /** The phone number is not the person's own number for messages, confirmed as theirs, so nothing is texted to it (MSG-9). */
    case PhoneNotConfirmed = 'phoneNotConfirmed';

    /** The wording of the consent to texts was changed since it was shown: show the current wording and ask again (MSG-9). */
    case ConsentWordingChanged = 'consentWordingChanged';

    /** The person has no phone number for messages on record, so there is nothing to confirm: add one first (SEC-14). */
    case NoPhoneOnRecord = 'noPhoneOnRecord';

    /** The code typed is not the code texted to the number. The code stands until it runs out or has had five wrong answers (SEC-14). */
    case PhoneCodeWrong = 'phoneCodeWrong';

    /** No code stands for the number on record: none was asked, it ran out, it had five wrong answers, it was used, or the number changed since it was sent. Ask for a new one (SEC-14). */
    case PhoneCodeRanOut = 'phoneCodeRanOut';

    // The broadcasts part.

    /**
     * The broadcast's send was set, started or finished, so it is no longer changed (MSG-4): cancel a send that
     * has not started to change the broadcast again. A broadcast with a message on record, a test among them, is
     * kept, and one whose send finished has nothing left to cancel.
     */
    case AlreadySent = 'alreadySent';

    /**
     * The broadcast sends an announcement, so it is written, sent and canceled only through the announcement:
     * change or retire the announcement instead (MSG-12).
     */
    case BroadcastOfAnnouncement = 'broadcastOfAnnouncement';

    // The permissions part.

    /** A holding of this role cannot be limited to that record (PRM-5). */
    case LimitNotAllowed = 'limitNotAllowed';

    /**
     * The role carries the global admin permission, so it has all permissions and the permissions it holds
     * cannot be changed (D295).
     */
    case RoleHasAllPermissions = 'roleHasAllPermissions';

    /**
     * A certification never carries the global admin permission, since a certification can expire: it is
     * given with a role (PRM-3, PRM-7).
     */
    case GlobalAdminOnCertification = 'globalAdminOnCertification';

    // The hand-overs part.

    /** The hand-over has ended: the admin took the screen back, or it ran out (SEC-33). */
    case HandOverEnded = 'handOverEnded';

    // The billing part.

    /** Both records pay for a membership that has not ended, each on its own billing day. End the one made by mistake, then merge (PAY-33, MEM-14). */
    case BillingDayConflict = 'billingDayConflict';

    // Signing in on a frontend.

    /**
     * The address and the password do not go together. It never says which, and it is the same for an
     * address on file and one that is not, for a person who may not sign in, and for a password that was
     * switched off (SEC-16, API-13).
     */
    case SignInRefused = 'signInRefused';

    /**
     * The password is right and shorter than the least length that applies to the person now, so it no
     * longer signs them in (R99).
     */
    case PasswordTooShort = 'passwordTooShort';

    /** The link was used already, has run out, or was sent for another browser (SEC-20, R91). */
    case LinkNotWorking = 'linkNotWorking';

    /**
     * Another emailed link was opened in the browser since the page that pressed was shown, so the press
     * names an opening the browser no longer holds, and nothing was done (SEC-32). The frontend shows the
     * page again, naming the link open now.
     */
    case AnotherLinkOpened = 'anotherLinkOpened';

    /**
     * The sign-in in progress waited too long for its next step, or its person may no longer sign in. The
     * person starts again (SEC-2).
     */
    case SignInRanOut = 'signInRanOut';

    /**
     * The browser the call is made for is not signed in to the sign-in session the call is for (SEC-21,
     * R91). The frontend signs the person in again.
     */
    case SignInNeeded = 'signInNeeded';

    /** The person has no sign-in address, so a password would not let them sign in. Give them one first (SEC-69, MEM-20). */
    case NoSignInAddress = 'noSignInAddress';

    /** The person is a system admin, whose sign-in is restored from the server's command line and never by a temporary password (SEC-69, OPS-31). */
    case SystemAdminRecord = 'systemAdminRecord';

    // The ledger part.

    /** That is more than the person has in credit, so it cannot be paid out (PAY-41), or a credit given for a reimbursement is spent in part, so it cannot be taken back whole (PAY-77). */
    case NotEnoughCredit = 'notEnoughCredit';

    /**
     * The order to pay credit out was made longer ago than the ledger's setting allows, so it is no longer
     * confirmed: the payout is ordered again (PAY-41).
     */
    case PayoutOrderLapsed = 'payoutOrderLapsed';

    // The recovery part.

    /**
     * The payment problem is no longer open: it was paid, an admin closed it, or what it was for ended. It
     * is not tried again, held or closed (PAY-22).
     */
    case CaseNotOpen = 'caseNotOpen';

    // The API layer.

    /**
     * The operation is refused without an Idempotency-Key, and none came (API-4). A repeat of it would
     * do it twice, so a client sends a key with every call of it.
     */
    case IdempotencyKeyNeeded = 'idempotencyKeyNeeded';

    /**
     * The write changes a record, or acts on one the caller was shown, and came without the record's version
     * tag in If-Match, which is asked of a caller who is given the record (API-26). The client reads the record
     * and sends its etag.
     */
    case IfMatchNeeded = 'ifMatchNeeded';

    /**
     * The record, which the caller is given, changed since they read the version tag sent in If-Match, so
     * nothing was written (API-26). The client reads the record again and makes the change there. One code for the whole API.
     */
    case ChangedSinceRead = 'changedSinceRead';

    // The incoming webhooks part.

    /**
     * Nothing of the call's body is kept, so it cannot be played again: it was refused, or the daily
     * purge cleared it once it was done with (OPS-13).
     */
    case CallNotKept = 'callNotKept';

    /**
     * The call's plugin is switched off, so nothing would work the call, and it would wait for good:
     * give the plugin a state it is handed in first (OPS-13, INT-15).
     */
    case PluginSwitchedOff = 'pluginSwitchedOff';

    // The events part.

    /**
     * The area is held at that time by another event that is not canceled, a draft's or a private one's
     * included. The message names that event and its time, and nothing was saved (EVT-25, R396).
     */
    case AreaClash = 'areaClash';

    /** The event is canceled, so it is changed, moved, published or repeated no more (EVT-8). */
    case EventCanceled = 'eventCanceled';

    /** The event is over: its last meeting has ended, so it is moved, published or canceled no more (EVT-8). */
    case EventEnded = 'eventEnded';

    /** The announcement has ended, by its end or by being retired, so it is changed no more (MSG-12). */
    case AnnouncementEnded = 'announcementEnded';

    /**
     * The event lacks what publishing asks: a meeting that has not ended, a place, and, where people
     * register here, its prices, a class's its course's. Or a course's change would clear a price that a
     * published class of it, not over, needs. fields names each thing missing (EVT-1, EVT-5, EVT-8).
     */
    case EventIncomplete = 'eventIncomplete';

    /**
     * An age line names an age that starts no age band as the bands are set now. fields names the line
     * (AGE-2, AGE-4).
     */
    case AgeBandUnknown = 'ageBandUnknown';

    /**
     * A private event is never published, and a published event is never made private: it is canceled
     * instead (EVT-26).
     */
    case PrivateNotPublished = 'privateNotPublished';

    /**
     * What a class is, who can come and what it costs are its course's, so a class is never sent them: its
     * title, its text, its categories, who can come, whether agreements are asked, its seats, its prices and its materials
     * fee are changed on the course, and so is the tax class its seat and its materials fee are set apart
     * in (PAY-67). fields names each sent (EVT-1, R570).
     */
    case SetOnTheCourse = 'setOnTheCourse';

    /** An event's course is named when it is made and changes only while it is not published (EVT-1). */
    case CourseFixed = 'courseFixed';

    /** A person named newly as an instructor of a class is not on its course's list of instructors. fields names each (EVT-11, CERT-11). */
    case NotCourseInstructor = 'notCourseInstructor';

    // The registrations part.

    /** Every seat of the event is taken, so nobody more can register (EVT-6). */
    case EventFull = 'eventFull';

    /** The pricing level chosen has reached its number at the event, so nobody more registers as it; another level may still have room (EVT-43). */
    case PricingLevelSoldOut = 'pricingLevelSoldOut';

    /** The time until which a person changes the pricing level of their own registration has passed: the event's number of hours before its first meeting (EVT-44). An admin or an instructor of the class still may, until attendance is submitted. */
    case PricingLevelChangeClosed = 'pricingLevelChangeClosed';

    /** The event lets no person change the pricing level of their own registration (EVT-44). An admin or an instructor of the class still may, until attendance is submitted. */
    case PricingLevelChangeNotAllowed = 'pricingLevelChangeNotAllowed';

    /** The event has seats left for the caller, so they register instead of joining its waitlist (EVT-31). */
    case EventNotFull = 'eventNotFull';

    /** Registration for the event has closed: it closes when the event starts, unless the event says sooner (EVT-3). */
    case RegistrationClosed = 'registrationClosed';

    /** The person holds a registration for the event already, which has not been canceled (EVT-3). */
    case AlreadyRegistered = 'alreadyRegistered';

    /** Nobody registers for the event here: it is one to just come to (EVT-28). */
    case RegistrationNotHere = 'registrationNotHere';

    /** The registration holds no class pass that works, so there is none to send again: a pass is given only with a seat priced as a nonmember's (EVT-33). */
    case PassNotIssued = 'passNotIssued';

    /**
     * The event's line for the person's age band on the day it starts keeps them out, or their age is not
     * known where the event asks it. The words say which, and what to do (AGE-4, AGE-6).
     */
    case AgeLineExcludes = 'ageLineExcludes';

    /**
     * A payment is still going through, so this is not done yet: once the payment company answers, it can
     * be. A registration is not canceled, and the same item of the Store is not taken again for the same
     * person, while one is (PAY-16, EVT-7, SVC-2).
     */
    case PaymentUnderWay = 'paymentUnderWay';

    /**
     * Other registrations of the person are linked to this one, since one rests on the other for a
     * certification on its way, so canceling it cancels them too. The refusal names them, `linked`; the
     * cancel sent again with `cancelLinked` cancels them all together. The link that manages one
     * registration is refused with any linked, flag or not (CERT-5, EVT-7).
     */
    case CancelsLinked = 'cancelsLinked';

    /**
     * The registration is not one to check in, or to mark, at that meeting, or to change the pricing level of:
     * it is of another event, it is not confirmed (waiting, held unpaid or canceled), the meeting is of another event, the meeting's
     * day has not come for a no-show mark, or it is earlier than a check-in is taken where the organization
     * refuses an early one outright. The words say which, and when it can be done (EVT-9).
     */
    case RegistrationNotValid = 'registrationNotValid';

    /**
     * Nobody may write about the registration now (EVT-46): its class's time for messages has passed, a set
     * number of days after its last meeting ends, it names no instructor, or it is a general event, which has
     * none. The words say which.
     */
    case MessagingClosed = 'messagingClosed';

    /**
     * The person is checked in at that meeting already, so nothing changes. The refusal carries the
     * check-in as it stands, with when they were checked in (EVT-9).
     */
    case AlreadyCheckedIn = 'alreadyCheckedIn';

    /**
     * The class's attendance is submitted, so its marks are changed no more, but by an admin who manages
     * events (EVT-10).
     */
    case AttendanceSubmitted = 'attendanceSubmitted';

    /** The person is checked in at no meeting of the class, so they are not marked completed. Check them in first (EVT-10). */
    case NotCheckedIn = 'notCheckedIn';

    /** The class's last meeting has not started, so its attendance is not submitted yet (EVT-10). */
    case LastMeetingNotStarted = 'lastMeetingNotStarted';

    /** The registration is the caller's own, and only an admin who manages events marks a person's own completion (EVT-10). */
    case OwnRegistration = 'ownRegistration';

    /** A meeting the change would remove has people checked in or marked no-shows at it, so it stays; the refusal names it (EVT-9). */
    case MeetingHasAttendance = 'meetingHasAttendance';

    /**
     * The person whose code was scanned at a class's check-in is not registered for the class, so nobody
     * is checked in. The refusal names nobody, and carries `seatFree`, whether a seat is free for them to
     * register themselves (EVT-9, POR-12).
     */
    case NotRegistered = 'notRegistered';

    /**
     * The code scanned at a class's check-in is not taken as anyone's: no code was found, it belongs to
     * nobody, or it does not work now. The refusal carries `reason`, which of those, and never says whose
     * the code is (EVT-9, POR-12).
     */
    case CredentialNotAccepted = 'credentialNotAccepted';

    /**
     * The event walk-in code sent does not let the person in: it is wrong, it is another event's, or it no
     * longer works, having run out, been used or been replaced by a newer one. One answer whatever the
     * cause, and the instructor makes a new one (EVT-40).
     */
    case WalkInCodeRefused = 'walkInCodeRefused';

    /**
     * What the call would charge is not the amount its caller was shown, `expectedTotal`: as where the price
     * changed after a read gave it, a renewal's prorated days moved on at midnight, room under the included
     * units was taken meanwhile, or a guardian registers a child with an event walk-in code whose price is
     * not theirs. Nothing is charged or written, and an event walk-in code stays open. The refusal carries
     * `total`, what the call would charge, so the new amount can be shown (EVT-40, PAY-16).
     */
    case PriceChanged = 'priceChanged';

    /**
     * The person is not waiting to sign at a class's check-in, so no signature request is made for them:
     * they are checked in already, or they are current in everything the event asks (AGR-6).
     */
    case NotWaiting = 'notWaiting';

    /**
     * The signature request does not let the person sign: it ran out, was signed already, was replaced by
     * a newer code, or the class or its maker no longer takes attendance. One answer whatever the cause,
     * and the instructor makes a new one (AGR-6).
     */
    case SignatureRequestRefused = 'signatureRequestRefused';

    /**
     * The link to sign has no address to go to: none was typed, and neither the person nor, for
     * a person under 18, a parent or guardian on record has one. Names the field `email` (AGR-6).
     */
    case EmailNeeded = 'emailNeeded';

    /**
     * The person is current in the agreement already, so no signature request is made for them to sign it
     * at onboarding (MEM-22), or is current in everything a check-in tablet's place requires, so a scan
     * there asks nothing (HW-12); or the part signed, the person's own or a parent's or guardian's, counts
     * already for that version (AGR-8).
     */
    case AlreadySigned = 'alreadySigned';

    /**
     * The meeting starts later than the organization's minutes from now, so a check-in at it, or Start
     * class, is not taken yet, and nothing changed. The words give the meeting's day and time, so a class
     * opened on the wrong day is caught. The refusal carries `opensAt`, from when it is taken without a word.
     * Send allowEarly to take it anyway.
     */
    case TooEarly = 'tooEarly';

    // The class requests part.

    /** A class of the course is coming, so the person registers for it or joins its waitlist instead of asking (EVT-17). */
    case ClassScheduled = 'classScheduled';

    /** The person has an open request for the course already (EVT-17). */
    case AlreadyRequested = 'alreadyRequested';

    // The teaching offers part.

    /** The course has no need of a teacher now, or the class has an instructor or is not coming (EVT-18). */
    case TeacherNotNeeded = 'teacherNotNeeded';

    /** The instructor has an open offer for the course or the class already (EVT-18). */
    case AlreadyOffered = 'alreadyOffered';

    /** The offer to teach was accepted, declined or withdrawn already (EVT-18). */
    case OfferEnded = 'offerEnded';

    // The instructor applications part.

    /** The person is on the course's list of instructors already, so they do not apply to teach it (EVT-41). */
    case AlreadyInstructor = 'alreadyInstructor';

    /** The person has an open application to teach the course already (EVT-41). */
    case AlreadyApplied = 'alreadyApplied';

    /** The instructor application was accepted, declined or withdrawn already (EVT-41). */
    case ApplicationEnded = 'applicationEnded';

    // The class change requests part.

    /**
     * The class has a request to move or cancel it waiting for an admin already, so a second is not made.
     * The refusal carries the pending one, by its id and type (EVT-11).
     */
    case ChangeRequestPending = 'changeRequestPending';

    /** The request to move or cancel the class was approved, declined or withdrawn already (EVT-11). */
    case ChangeRequestDecided = 'changeRequestDecided';

    // The no-shows part.

    /**
     * The block from registering was approved, declined or withdrawn already, so it is not decided again;
     * or, to end it early, it does not hold now (EVT-21).
     */
    case RegistrationBlockDecided = 'registrationBlockDecided';

    /**
     * The person cannot register now, so they are not registered, and nothing they hold already is changed:
     * a block for missed classes, or, to anyone but the person and an admin, anything else that keeps them
     * from registering, said without why. The refusal carries `blockedUntil`, when it ends, where it has an
     * end, and names the person's field (EVT-21).
     */
    case RegistrationBlocked = 'registrationBlocked';

    /**
     * The address typed by a caller nobody signed in cannot register online now. The refusal gives no
     * reason and names nobody (EVT-4, EVT-21).
     */
    case EmailRefused = 'emailRefused';

    /** The registration is not a no-show, so nothing of one is excused or acknowledged (EVT-21). */
    case NotANoShow = 'notANoShow';

    /**
     * The no-show is not appealed now: appeals of it closed, it is appealed already, or it no longer
     * counts; or, to decline an appeal, it was decided or withdrawn already (EVT-22).
     */
    case AppealClosed = 'appealClosed';

    // The class reviews part.

    /** The class review was answered already, and a review is answered once and never changed (EVT-47). */
    case AlreadyAnswered = 'alreadyAnswered';

    /**
     * The class review is closed: the days a review stays open after it was asked have passed, so it is not
     * answered and takes no picture (EVT-47).
     */
    case ReviewClosed = 'reviewClosed';

    /** The class review has as many pictures as a review may have, five. Remove one first (EVT-47). */
    case ClassReviewPictureLimitReached = 'classReviewPictureLimitReached';

    // The time entries part.

    /**
     * Start class or End class was pressed for a class that is not timed, or outside the time a class's times are taken:
     * Start class earlier than it is taken where the organization refuses an early one outright, End
     * class before the start of the meeting's day, or either more than twelve hours after its scheduled
     * start. The message says which, and when it can be done; an admin who manages money corrects a time
     * after that (INS-2).
     */
    case NotTeachingTime = 'notTeachingTime';

    // The plugins part.

    /**
     * A setting that is needed is not set: one the plugin's manifest marks as needed, so the plugin cannot
     * be put in use (INT-6), or one of the system's own, such as the organization's postal address that a
     * broadcast by email ends with (MSG-5). Set each one fields names first.
     */
    case SettingsNeeded = 'settingsNeeded';

    /**
     * The state sent back from a plugin's company after granting access is unknown, used, past its ten
     * minutes, or another plugin's or another person's (INT-17). Press Connect again.
     */
    case ConnectionStateRefused = 'connectionStateRefused';

    // The accounting export part.

    /**
     * The accounting package refused a posting for something a person must mend: a mapping to an account,
     * item or vendor it no longer holds, a vendor to pick, or a connection to make again (PAY-15, QBO-5).
     * The posting waits for Retry.
     */
    case NeedsPerson = 'needsPerson';

    /**
     * The object a posting made in the accounting package was deleted there (QBO-5). It is made again only
     * by Post again.
     */
    case GoneThere = 'goneThere';

    /** The posting is not in a state that allows this: Retry takes a failed one or one that needs a person, Post again one whose object was deleted there (PAY-15). */
    case PostingStateRefused = 'postingStateRefused';

    /** Post again was asked while the object the posting made is still in the accounting package (QBO-5). */
    case StillThere = 'stillThere';

    // The job queue part.

    /**
     * A failed item cannot be tried again: the work it names is no longer in the code, so it would only
     * fail again, or its task list is one no worker takes, so it would wait for good (R370). It stays failed.
     */
    case NotRunnable = 'notRunnable';
    /**
     * The call came with a key from outside the networks it may be used from (API-22, SEC-60): its own
     * ranges, or the building's network, which holds only a connection straight from an address on the
     * building's list and never one through the tunnel. The key is kept, and works again from its networks.
     */
    case AddressNotAllowed = 'addressNotAllowed';

    /**
     * The request came over plain HTTP, where the server takes three calls and no other: the access check,
     * the read of who is calling and the health report, each only from a working key of legacy hardware,
     * alone, from the building's network, while the setting `legacyHardwarePlainHttpEnabled` is on
     * (SEC-68). Call over HTTPS.
     */
    case HttpsRequired = 'httpsRequired';

    /**
     * Another run is bringing the search copy in step with the records now, a rebuild or the hourly catch-up,
     * so no rebuild is ordered (ADM-13, R602). Order it again once that run ends.
     */
    case SearchRunInProgress = 'searchRunInProgress';

    /**
     * The record is still in use, so it is not retired or deleted: an area or a tool not retired is inside
     * the area, or hardware not retired is located at the tool or the area, or states it runs the hardware
     * release (HW-15). Retire, move or update those first.
     */
    case StillInUse = 'stillInUse';

    /** The tool or area has as much hardware located at it as one may have, eight pieces. Move one away first. */
    case LocationFull = 'locationFull';

    /** The hardware cannot be unlocked by hand now; the hardware's `cannotUnlockReason` says why, and the words say it to a person (HW-16). */
    case CannotUnlock = 'cannotUnlock';

    /**
     * The area cannot go inside the area named: that is the area itself or an area inside it, or the area,
     * or an area inside it, would then be more than four levels deep. Choose another (D285).
     */
    case ParentNotAllowed = 'parentNotAllowed';

    /** This purchase is no longer open: its time ran out, it was canceled, or it is paid already. The words say which (PAY-2). */
    case PurchaseExpired = 'purchaseExpired';

    /** What this is for has ended, a membership lapsed or a service expired, so it is not paid now. Come back with a new term (PAY-29). */
    case TermEnded = 'termEnded';

    /** This payment was begun too long ago and has run out at the payment company. Start it again (PAY-2). */
    case CheckoutExpired = 'checkoutExpired';

    /** This purchase has something to pay, so it is completed by paying it at a checkout (PAY-2). */
    case PaymentNeeded = 'paymentNeeded';

    // The joining part.

    /**
     * The email address given is on file already, so nobody joins with it as someone new. Sign in with it,
     * with a password or a link, and join as yourself (MEM-4, D224).
     */
    case AccountExists = 'accountExists';

    /** The person holds a membership that has not ended, so they do not join again (MEM-4). */
    case AlreadyMember = 'alreadyMember';

    /** The membership's first term starts when its holder completes the course its plan names, so its plan does not change until then (MEM-24). */
    case TermNotStarted = 'termNotStarted';

    // The money fixes to the ledger.

    /** A refund of this is on its way at the payment company, so it is not voided or decided now. Wait until the refund is settled (PAY-10). */
    case RefundUnderWay = 'refundUnderWay';

    /** The payment's charge is disputed at the payment company, open or lost, so it is not refunded here (PAY-11). */
    case PaymentDisputed = 'paymentDisputed';

    // The membership changes part.

    /** This membership has ended, so it is not changed now. A person whose membership ended joins again (MEM-9, MEM-4). */
    case MembershipEnded = 'membershipEnded';

    /** This membership does not renew: it was canceled, or an admin assigned it. Keep it first, or ask an admin (MEM-9, MEM-11). */
    case NotRenewing = 'notRenewing';

    /**
     * The date of birth puts the person outside the age group they were added or invited as, on the day they
     * were. The payer adds or invites them again in the right age group (MEM-2, D271).
     */
    case AgeBandMismatch = 'ageBandMismatch';

    /** The membership's grace was not extended, so there is no extension to clear (PAY-26). */
    case NoGraceExtension = 'noGraceExtension';

    /** The membership is not in grace now, in good standing or lapsed, so its grace is not extended (PAY-26). */
    case NotInGrace = 'notInGrace';

    /** A renewal has used a month of this grant of free months, so it is not taken back (PAY-73). */
    case FreeMonthsUsed = 'freeMonthsUsed';

    // The refund of a payment the old system took.

    /** The payment company's charge of that id does not match this payment, or another payment carries it; `fields.companyReference` names the fact (PAY-10, D217). */
    case ChargeNotMatched = 'chargeNotMatched';

    // The badges part.

    /** The person has as many phones enrolled for the badge as a person may have. Revoke one first (ACC-26). */
    case BadgeEnrollmentLimitReached = 'badgeEnrollmentLimitReached';

    /** That public key is enrolled already, so it is not enrolled again. Make a new key (ACC-5). */
    case PublicKeyTaken = 'publicKeyTaken';

    // The certifications part.

    /** The person holds this certification already, and its renewal has not opened yet. Grant it again once it is due for renewal (CERT-7). */
    case CertificationHeld = 'certificationHeld';

    /** This certification is not renewed by a new grant: the person renews it by its refresher course or the course that grants it (CERT-7). */
    case RenewalMethodNotAllowed = 'renewalMethodNotAllowed';

    /** This certification is not granted by hand: it is granted by completing the course that grants it (CERT-1, CERT-4). */
    case NotGrantedByHand = 'notGrantedByHand';

    /** A tool or an area still requires this certification, or an item still includes units with it, so it is not deleted. Remove it from what they require, or take it off the item's included units, first (CERT-2, SVC-11). */
    case CertificationInUse = 'certificationInUse';

    /** The course grants no certification, so its instructors can't be shown the members who have not completed it: a course whose roster scope is `notCompleted` grants one at least. Choose what it grants first (EVT-1). */
    case CourseGrantsNothing = 'courseGrantsNothing';

    /** The class requires a certification the person does not hold, current or due for renewal, so no seat is given. The refusal names each one lacking; completing the course that grants it gets it (CERT-5). */
    case CertificationRequired = 'certificationRequired';

    /** The person does not meet every requirement of the certification, those it takes from an area that marks it as required among them, so it is not granted. The refusal names each certification with what is missing (CERT-15). */
    case RequirementsNotMet = 'requirementsNotMet';

    // The access cards part.

    /** That card is assigned to someone already, so it is not assigned again. Unassign it first, or use another card (ACC-18). */
    case AccessCardTaken = 'accessCardTaken';

    /** The person has not set up their own way to sign in, so they are given no card yet: they come in with their parent (D273). */
    case SignInNotSetUp = 'signInNotSetUp';

    // The legacy subscriptions part.

    /** A payment the payment company took after that day is on record, so the subscription did not end then. Check the day at the payment company (PAY-56, INT-16). */
    case PaidAfterEnd = 'paidAfterEnd';

    // The channels part.

    /** The channel is synced already, so it is not made a directory sync again: stop syncing that one first to follow another set of people (SLK-4). */
    case ChannelAlreadySynced = 'channelAlreadySynced';

    /** No channel is made with that name: a channel at the chat service already has it, or the chat service would not make a channel with it. Choose an existing channel, or another name (SLK-4). */
    case ChannelNameTaken = 'channelNameTaken';

    /** The channel cannot be synced: the chat plugin does not add or remove people in channels, the chat service does not list the channel, or its app may not join it (SLK-4). */
    case ChannelNotSyncable = 'channelNotSyncable';

    // The legal name part.

    /** The legal name was accepted at an ID check, and only an admin who may correct names changes it, by setPersonLegalName (MEM-13). */
    case LegalNameLocked = 'legalNameLocked';

    /** The two records have different legal names, and an ID check accepted the one of the record merged. Correct the legal name first, then merge (MEM-13, MEM-14). */
    case LegalNameConflict = 'legalNameConflict';

    // The instructor pay part.

    /** A line named for a payment to an instructor waits for approval, is another instructor's, or is on a payment that is not voided (INS-6). */
    case EarningNotPayable = 'earningNotPayable';

    /** The payment to an instructor is voided already (INS-6). */
    case PaymentVoided = 'paymentVoided';

    /** The reimbursement request no longer waits: it was approved, declined or withdrawn already; or, for a void, it is not approved, or is voided already (PAY-76, PAY-77). */
    case ReimbursementRequestEnded = 'reimbursementRequestEnded';

    // The billing switch part.

    /** The import source has not brought the membership in the last 15 minutes: refresh it from the source, then switch it (MIG-14). */
    case SourceRecordStale = 'sourceRecordStale';

    /** The import source still renews the membership automatically, or does not say: stop the renewal there, then refresh it (MIG-14). */
    case SourceStillRenews = 'sourceStillRenews';

    // The referrals part.

    /** Referrals are not offered now, so no referral code is given (REF-1). */
    case ReferralsOff = 'referralsOff';

    // The feedback part.

    /** The feedback report is of a version of the Feedback widget's protocol the server does not take: the page is out of date (ADM-19). */
    case ReportVersionUnsupported = 'reportVersionUnsupported';

    /** The screenshot or the recording is larger than a feedback report takes. fields names which (ADM-19). */
    case AttachmentTooLarge = 'attachmentTooLarge';

    /** The screenshot or the recording is not of a type a feedback report takes, or its picture is too large. fields names which (ADM-19). */
    case AttachmentRefused = 'attachmentRefused';

    /** The feedback report is closed already (ADM-19). */
    case ReportClosed = 'reportClosed';

    // The violations part.

    /** The violation was withdrawn, and a withdrawn violation is not changed, reviewed or withdrawn again (VIO-8). */
    case ViolationWithdrawn = 'violationWithdrawn';

    /** The violation carries a review already, and one review is recorded on a violation (VIO-5). */
    case AlreadyReviewed = 'alreadyReviewed';

    /** The violation no longer counts, and a review is recorded only on one that counts (VIO-5). */
    case ViolationNotCounting = 'violationNotCounting';

    /** The violation has as many files as a violation may have. Remove one first (VIO-2). */
    case ViolationFileLimitReached = 'violationFileLimitReached';

    /**
     * The type of refusal this code is, so one code always leaves with one status.
     */
    public function type(): RefusalType
    {
        return match ($this) {
            self::Malformed => RefusalType::Malformed,
            self::NoCredential => RefusalType::NoCredential,
            self::PermissionMissing,
            self::ScopeExcludes,
            self::SecondFactorNeeded,
            self::ReauthenticationNeeded,
            self::AddressBlocked,
            self::RoleHolder,
            self::SystemAdminRecord => RefusalType::Forbidden,
            self::NotFound => RefusalType::NotFound,
            self::OverLimit => RefusalType::RateLimited,
            self::RequestTooLarge => RefusalType::TooLarge,
            self::Unexpected => RefusalType::Unexpected,
            self::Unavailable => RefusalType::Unavailable,
            self::NoReauthenticationAsked,
            self::ReturnAddressRefused,
            self::UnknownReference,
            self::InChargeElsewhere,
            self::SameRecord,
            self::SignInOnRecord,
            self::OwnSecondFactor,
            self::OwnRoles,
            self::GuardianNotAdult,
            self::NotUnder18,
            self::PermissionNotHeld,
            self::ExportPermissionNeeded,
            self::InterfaceVersionMismatch,
            self::RealSystemInDevelopment,
            self::AddressRefused,
            self::NotSchedulable,
            self::NoWorkingChannel,
            self::NotStructured,
            self::OwnAddress,
            self::OwnRecord,
            self::NoSignInAddress,
            self::PersonDoesNotWorkTaskList,
            self::TaskLeavesByFact,
            self::DateOfBirthOnRecord,
            self::EndOnlyEarlier,
            self::ChatTransportOff,
            self::WordingDropsParameter,
            self::KeyedSetting => RefusalType::Rule,
            self::IdempotencyKeyReused,
            self::IdempotencyKeyInFlight,
            self::LastSystemAdmin,
            self::RoleStillHeld,
            self::NoticesGoToRole,
            self::RoleAlreadyHeld,
            self::StillDependedOn,
            self::TakenByAnother,
            self::NotFailed,
            self::RunInProgress,
            self::FullRunNeeded,
            self::HouseholdConflict,
            self::DateOfBirthConflict,
            self::AlreadySuspended,
            self::AlreadyEnded,
            self::AlreadyRetired,
            self::NameTaken,
            self::ChatAccountTaken,
            self::NoSecondFactor,
            self::UndoPending => RefusalType::Conflict,
            // The checkout guard part.
            self::CheckoutPaused => RefusalType::Unavailable,
            self::ChallengeNeeded => RefusalType::Rule,
            // The pricing part.
            self::PriceUnavailable => RefusalType::Unavailable,
            self::CodeRefused,
            self::CurrencyRefused,
            self::TaxRateNeeded => RefusalType::Rule,
            self::CodeTaken => RefusalType::Conflict,
            // The payments part.
            self::MethodAlreadySaved,
            self::NothingOwed,
            self::ChargeNotStuck => RefusalType::Conflict,
            self::NoSavedMethod,
            self::PluginNotOffered => RefusalType::Rule,
            // The payment reports part.
            self::RefundTooLarge,
            self::PartRefundNotOffered,
            self::RefundOrderLapsed,
            self::NotRefundableHere,
            self::PaidThroughStays => RefusalType::Rule,
            self::RefundNotStuck => RefusalType::Conflict,
            // The sign-in part.
            self::LinkRefused => RefusalType::NoCredential,
            // The agreements part.
            self::VersionNotCurrent,
            self::ScanNotTaken => RefusalType::Conflict,
            self::GuardianNeeded,
            self::SignerNeeded,
            self::AgeNeeded,
            self::AgreementNeeded,
            self::GuestsNotAllowed => RefusalType::Rule,
            // The services part.
            self::NoUnitFree,
            self::OfferRanOut,
            self::UnitNumberTaken,
            self::UnitHeld,
            self::UnitNotHeld,
            self::RecurringItemStillRuns,
            self::RecurringItemEnded,
            self::RecurringItemNotRenewable,
            self::ItemNotOffered,
            self::ItemNotFull => RefusalType::Conflict,
            self::ItemNotNumbered,
            self::ItemPictureLimitReached => RefusalType::Rule,
            // The reports part.
            self::SavedViewNameTaken => RefusalType::Conflict,
            self::RunTruncated => RefusalType::Rule,
            // The membership changes part.
            self::NotInGoodStanding => RefusalType::Rule,
            self::HouseholdFull,
            self::PlanChangeWaiting,
            self::AlreadyAssigned => RefusalType::Conflict,
            // The pages part.
            self::AudienceExcludes => RefusalType::Forbidden,
            self::FileRefused => RefusalType::Rule,
            self::DocumentRetired,
            self::DocumentNotAgreement,
            self::DocumentIsPdf,
            self::DocumentIsLink,
            self::DocumentInUse,
            self::DocumentVersionCurrent,
            self::DocumentVersionSigned => RefusalType::Conflict,
            // The notifications part.
            self::ChannelNeeded,
            self::ConsentNeeded,
            self::PhoneNotConfirmed,
            self::NoPhoneOnRecord,
            self::PhoneCodeWrong => RefusalType::Rule,
            self::ConsentWordingChanged,
            self::PhoneCodeRanOut => RefusalType::Conflict,
            // The broadcasts part.
            self::AlreadySent,
            self::BroadcastOfAnnouncement => RefusalType::Conflict,
            // The permissions part.
            self::LimitNotAllowed,
            self::RoleHasAllPermissions,
            self::GlobalAdminOnCertification => RefusalType::Rule,
            // The hand-overs part.
            self::HandOverEnded => RefusalType::Conflict,
            // The billing part.
            self::BillingDayConflict => RefusalType::Conflict,
            // Signing in on a frontend.
            self::SignInRefused,
            self::PasswordTooShort,
            self::LinkNotWorking => RefusalType::Rule,
            self::SignInRanOut,
            self::AnotherLinkOpened => RefusalType::Conflict,
            self::SignInNeeded => RefusalType::NoCredential,
            // The ledger part.
            self::NotEnoughCredit,
            self::PayoutOrderLapsed => RefusalType::Rule,
            // The recovery part.
            self::CaseNotOpen => RefusalType::Conflict,
            // The API layer.
            self::IdempotencyKeyNeeded => RefusalType::Malformed,
            self::IfMatchNeeded => RefusalType::PreconditionRequired,
            self::ChangedSinceRead => RefusalType::PreconditionFailed,
            // The incoming webhooks part.
            self::CallNotKept,
            self::PluginSwitchedOff => RefusalType::Conflict,
            // The events part.
            self::AreaClash,
            self::EventCanceled,
            self::EventEnded,
            self::AnnouncementEnded => RefusalType::Conflict,
            self::EventIncomplete,
            self::AgeBandUnknown,
            self::PrivateNotPublished,
            self::SetOnTheCourse,
            self::CourseFixed,
            self::NotCourseInstructor => RefusalType::Rule,
            // The registrations part.
            self::EventFull,
            self::PricingLevelSoldOut,
            self::PricingLevelChangeClosed,
            self::PricingLevelChangeNotAllowed,
            self::EventNotFull,
            self::RegistrationClosed,
            self::AlreadyRegistered,
            self::PaymentUnderWay,
            self::CancelsLinked,
            self::AlreadyCheckedIn,
            self::AttendanceSubmitted,
            self::PriceChanged,
            self::NotWaiting,
            self::AlreadySigned,
            self::TooEarly,
            self::MeetingHasAttendance => RefusalType::Conflict,
            self::RegistrationNotValid,
            self::MessagingClosed,
            self::NotRegistered,
            self::CredentialNotAccepted,
            self::NotCheckedIn,
            self::LastMeetingNotStarted,
            self::OwnRegistration,
            self::RegistrationNotHere,
            self::PassNotIssued,
            self::WalkInCodeRefused,
            self::SignatureRequestRefused,
            self::EmailNeeded,
            self::AgeLineExcludes => RefusalType::Rule,
            // The class requests part.
            self::ClassScheduled,
            self::AlreadyRequested => RefusalType::Conflict,
            // The teaching offers part.
            self::TeacherNotNeeded,
            self::AlreadyOffered,
            self::OfferEnded => RefusalType::Conflict,
            // The instructor applications part.
            self::AlreadyInstructor,
            self::AlreadyApplied,
            self::ApplicationEnded => RefusalType::Conflict,
            // The class change requests part.
            self::ChangeRequestPending,
            self::ChangeRequestDecided => RefusalType::Conflict,
            // The no-shows part.
            self::RegistrationBlockDecided => RefusalType::Conflict,
            self::RegistrationBlocked,
            self::EmailRefused,
            self::NotANoShow => RefusalType::Rule,
            self::AppealClosed => RefusalType::Conflict,
            // The class reviews part.
            self::AlreadyAnswered => RefusalType::Conflict,
            self::ReviewClosed,
            self::ClassReviewPictureLimitReached => RefusalType::Rule,
            // The time entries part.
            self::NotTeachingTime => RefusalType::Rule,
            // The plugins part.
            self::SettingsNeeded,
            self::ConnectionStateRefused => RefusalType::Rule,
            // The accounting export part.
            self::NeedsPerson => RefusalType::Rule,
            self::GoneThere,
            self::PostingStateRefused,
            self::StillThere => RefusalType::Conflict,
            // The job queue part.
            self::NotRunnable => RefusalType::Rule,
            // The hardware part.
            self::AddressNotAllowed,
            self::HttpsRequired => RefusalType::Forbidden,
            // The search part.
            self::SearchRunInProgress => RefusalType::Conflict,
            // The tools and areas part.
            self::StillInUse,
            self::LocationFull => RefusalType::Rule,
            self::CannotUnlock => RefusalType::Rule,
            self::ParentNotAllowed => RefusalType::Rule,
            // The purchases part.
            self::PurchaseExpired,
            self::PaymentNeeded => RefusalType::Conflict,
            // The joining part.
            self::AccountExists,
            self::AlreadyMember => RefusalType::Conflict,
            self::TermNotStarted => RefusalType::Conflict,
            // The money fixes to billing.
            self::TermEnded => RefusalType::Conflict,
            self::CheckoutExpired => RefusalType::Conflict,
            // The money fixes to the ledger.
            self::RefundUnderWay,
            self::PaymentDisputed => RefusalType::Conflict,
            // The membership changes part.
            self::MembershipEnded,
            self::NotRenewing => RefusalType::Conflict,
            self::AgeBandMismatch => RefusalType::Rule,
            self::NoGraceExtension,
            self::NotInGrace,
            self::FreeMonthsUsed => RefusalType::Conflict,
            // The refund of a payment the old system took.
            self::ChargeNotMatched => RefusalType::Rule,
            // The badges part.
            self::BadgeEnrollmentLimitReached => RefusalType::Rule,
            self::PublicKeyTaken => RefusalType::Conflict,
            // The certifications part.
            self::CertificationHeld => RefusalType::Conflict,
            self::RenewalMethodNotAllowed,
            self::NotGrantedByHand,
            self::CertificationInUse,
            self::CourseGrantsNothing,
            self::CertificationRequired,
            self::RequirementsNotMet => RefusalType::Rule,
            // The access cards part.
            self::AccessCardTaken => RefusalType::Conflict,
            self::SignInNotSetUp => RefusalType::Rule,
            // The legacy subscriptions part.
            self::PaidAfterEnd => RefusalType::Rule,
            // The channels part.
            self::ChannelAlreadySynced,
            self::ChannelNameTaken => RefusalType::Conflict,
            self::ChannelNotSyncable => RefusalType::Rule,
            // The legal name part.
            self::LegalNameLocked => RefusalType::Rule,
            self::LegalNameConflict => RefusalType::Conflict,
            // The instructor pay part.
            self::EarningNotPayable,
            self::PaymentVoided => RefusalType::Conflict,
            self::ReimbursementRequestEnded => RefusalType::Conflict,
            // The billing switch part.
            self::SourceRecordStale => RefusalType::Conflict,
            self::SourceStillRenews => RefusalType::Rule,
            // The referrals part.
            self::ReferralsOff => RefusalType::Rule,
            // The feedback part.
            self::ReportVersionUnsupported => RefusalType::Malformed,
            self::AttachmentTooLarge => RefusalType::TooLarge,
            self::AttachmentRefused => RefusalType::Rule,
            self::ReportClosed => RefusalType::Conflict,
            // The violations part.
            self::ViolationWithdrawn,
            self::AlreadyReviewed,
            self::ViolationNotCounting => RefusalType::Conflict,
            self::ViolationFileLimitReached => RefusalType::Rule,
        };
    }
}
