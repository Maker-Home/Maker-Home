<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The status each refusal code is answered with (docs/design.md API-3), written by hand. A code added to
 * the catalogue adds its row here.
 */
final class RefusalCodes
{
    /** @var array<string, int> */
    public const array ROWS = [
        'malformed' => 400,
        'noCredential' => 401,
        'permissionMissing' => 403,
        'scopeExcludes' => 403,
        'secondFactorNeeded' => 403,
        'reauthenticationNeeded' => 403,
        'notFound' => 404,
        'overLimit' => 429,
        'addressBlocked' => 403,
        'requestTooLarge' => 413,
        'idempotencyKeyReused' => 409,
        'idempotencyKeyInFlight' => 409,
        'unexpected' => 500,
        'unavailable' => 503,
        'noReauthenticationAsked' => 422,
        'returnAddressRefused' => 422,
        'unknownReference' => 422,
        'inChargeElsewhere' => 422,
        'sameRecord' => 422,
        'signInOnRecord' => 422,
        'roleHolder' => 403,
        'ownSecondFactor' => 422,
        'ownRoles' => 422,
        'lastSystemAdmin' => 409,
        'roleStillHeld' => 409,
        'noticesGoToRole' => 409,
        'roleAlreadyHeld' => 409,
        'guardianNotAdult' => 422,
        'notUnder18' => 422,
        'permissionNotHeld' => 422,
        'personOnlyPermission' => 422,
        'exportPermissionNeeded' => 422,
        'endDateNeeded' => 422,
        'interfaceVersionMismatch' => 422,
        'stillDependedOn' => 409,
        'realSystemInDevelopment' => 422,
        'addressRefused' => 422,
        'notSchedulable' => 422,
        'takenByAnother' => 409,
        'notFailed' => 409,
        'runInProgress' => 409,
        'noWorkingChannel' => 422,
        'notStructured' => 422,
        'ownAddress' => 422,
        'householdConflict' => 409,
        'ownRecord' => 422,
        'dateOfBirthConflict' => 409,
        'alreadySuspended' => 409,
        'chatAccountTaken' => 409,
        'noSecondFactor' => 409,
        'endOnlyEarlier' => 422,
        'chatTransportWindingDown' => 422,
        'undoPending' => 409,
        'wordingDropsParameter' => 422,
        'keyedSetting' => 422,
        'checkoutPaused' => 503,
        'challengeNeeded' => 422,
        'priceUnavailable' => 503,
        'codeRefused' => 422,
        'currencyRefused' => 422,
        'taxRateNeeded' => 422,
        'codeTaken' => 409,
        'methodAlreadySaved' => 409,
        'noSavedMethod' => 422,
        'pluginNotOffered' => 422,
        'nothingOwed' => 409,
        'chargeNotStuck' => 409,
        'refundTooLarge' => 422,
        'partRefundNotOffered' => 422,
        'refundOrderLapsed' => 422,
        'refundNotStuck' => 409,
        'notRefundableHere' => 422,
        'paidThroughStays' => 422,
        'linkRefused' => 401,
        'versionNotCurrent' => 409,
        'guardianNeeded' => 422,
        'scanNotTaken' => 409,
        'agreementKeyTaken' => 409,
        'agreementNeeded' => 422,
        'guestsNotAllowed' => 422,
        'noUnitFree' => 409,
        'offerRanOut' => 409,
        'unitNumberTaken' => 409,
        'unitHeld' => 409,
        'itemNotNumbered' => 422,
        'itemNotFull' => 409,
        'unitNotHeld' => 409,
        'recurringItemStillRuns' => 409,
        'savedViewNameTaken' => 409,
        'runTruncated' => 422,
        'notInGoodStanding' => 422,
        'householdFull' => 409,
        'planChangeWaiting' => 409,
        'alreadyAssigned' => 409,
        'audienceExcludes' => 403,
        'fileRefused' => 422,
        'pageRetired' => 409,
        'pageChangedSince' => 409,
        'channelNeeded' => 422,
        'consentNeeded' => 422,
        'phoneNotConfirmed' => 422,
        'consentWordingChanged' => 409,
        'noPhoneOnRecord' => 422,
        'phoneCodeWrong' => 422,
        'phoneCodeRanOut' => 409,
        'alreadySent' => 409,
        'limitNotAllowed' => 422,
        'roleHasAllPermissions' => 422,
        'handOverEnded' => 409,
        'billingDayConflict' => 409,
        // Signing in on a frontend.
        'signInRefused' => 422,
        'passwordTooShort' => 422,
        'linkNotWorking' => 422,
        'anotherLinkOpened' => 409,
        'signInRanOut' => 409,
        'signInNeeded' => 401,
        // The ledger part.
        'notEnoughCredit' => 422,
        'payoutOrderLapsed' => 422,
        // The recovery part.
        'caseNotOpen' => 409,
        // The API layer.
        'idempotencyKeyNeeded' => 400,
        // The incoming webhooks part.
        'callNotKept' => 409,
        'pluginSwitchedOff' => 409,
        // The events part.
        'areaClash' => 409,
        'eventCanceled' => 409,
        'eventEnded' => 409,
        'eventIncomplete' => 422,
        'ageBandUnknown' => 422,
        'privateNotPublished' => 422,
        'setOnTheCourse' => 422,
        'courseFixed' => 422,
        // The registrations part.
        'eventFull' => 409,
        'eventNotFull' => 409,
        'registrationClosed' => 409,
        'alreadyRegistered' => 409,
        'paymentUnderWay' => 409,
        'registrationNotHere' => 422,
        'passNotIssued' => 422,
        'ageLineExcludes' => 422,
        // The plugins part.
        'settingsNeeded' => 422,
        // The job queue part.
        'notRunnable' => 422,
        // The hardware part.
        'alreadySetUp' => 422,
        'addressNotAllowed' => 403,
        // The search part.
        'searchRunInProgress' => 409,
        'stillInUse' => 422,
        'locationFull' => 422,
        'parentNotAllowed' => 422,
        // The purchases part.
        'purchaseExpired' => 409,
        'paymentNeeded' => 409,
        // The joining part.
        'accountExists' => 409,
        'alreadyMember' => 409,
        // The money fixes to billing.
        'termEnded' => 409,
        'checkoutExpired' => 409,
        // The money fixes to the ledger.
        'refundUnderWay' => 409,
        'paymentDisputed' => 409,
        // The membership changes part.
        'membershipEnded' => 409,
        'notRenewing' => 409,
        'ageBandMismatch' => 422,
        // The refund of a payment the old system took.
        'chargeNotMatched' => 422,
        // The badges part.
        'badgeEnrollmentLimitReached' => 422,
        'publicKeyTaken' => 409,
        // The class requests part.
        'classScheduled' => 409,
        'alreadyRequested' => 409,

        // The certifications part.
        'certificationHeld' => 409,
        'renewalMethodNotAllowed' => 422,
        'notGrantedByHand' => 422,
        'certificationInUse' => 422,

        // The access cards part.
        'accessCardTaken' => 409,
        'signInNotSetUp' => 422,
        // The identity checks part.
        'imageNotKept' => 422,
        // The legacy subscriptions part.
        'paidAfterEnd' => 422,
        // The channels part.
        'channelAlreadyAutomatic' => 409,
        'channelNameTaken' => 409,
    ];
}
