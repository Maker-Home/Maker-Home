<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Enums\RefusalKind;

/**
 * The refusal codes (docs/design.md API-3, API-10): the catalogue `x-catalogues.refusalCodes`.
 *
 * Every refusal the API answers carries one of these, and its kind, and so its status, follows from the
 * code: one code always leaves with one status.
 */
enum RefusalCode: string
{
    /** The request does not match this specification. fields names what is at fault. */
    case Malformed = 'malformed';

    /** No credential was sent, or it is unknown, ended or run out. */
    case NoCredential = 'noCredential';

    /**
     * The caller does not hold the permission the operation requires. devMessage names the permission
     * (PRM-8).
     */
    case PermissionMissing = 'permissionMissing';

    /** The token's scope does not include the operation (API-24). */
    case ScopeExcludes = 'scopeExcludes';

    /**
     * The role's powers are not live: the second factor is not set up, or was last proven too long ago
     * (SEC-2, SEC-21). A client sends the person to the address `x-signInPages.secondFactorAgain` gives.
     */
    case SecondFactorNeeded = 'secondFactorNeeded';

    /** The operation asks for a fresh proof and the token carries none that counts (SEC-59). */
    case FreshProofNeeded = 'freshProofNeeded';

    /** The record does not exist, or is not the caller's (SEC-10). */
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

    /** The operation named asks for no fresh proof. */
    case NoProofAsked = 'noProofAsked';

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
     * The person holds a role, so the change belongs to a system admin (MEM-21), as does a merge of a
     * record that holds one (PRM-7).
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

    /** The person holds the role already, until another time: its end is changed instead (PRM-6). */
    case RoleAlreadyHeld = 'roleAlreadyHeld';

    /** A guardian is an adult. */
    case GuardianNotAdult = 'guardianNotAdult';

    /** A guardian is on record only for a person under 18. */
    case NotUnder18 = 'notUnder18';

    /** The maker cannot give a key a permission they do not hold (PRM-12). */
    case PermissionNotHeld = 'permissionNotHeld';

    /** The permission is for a person only and no key may hold it (PRM-14). */
    case PersonOnlyPermission = 'personOnlyPermission';

    /** This needs the permission to export personal data (PRM-12, INT-8). */
    case ExportPermissionNeeded = 'exportPermissionNeeded';

    /** A key that reads personal data carries an end date (PRM-12). */
    case EndDateNeeded = 'endDateNeeded';

    /** The provider was built for another version of its interface (INT-12). */
    case InterfaceVersionMismatch = 'interfaceVersionMismatch';

    /** Something still depends on the provider (INT-15). */
    case StillDependedOn = 'stillDependedOn';

    /**
     * This is a developer's machine, and the provider reaches an outside system: a developer's machine
     * runs on fake providers (OPS-6).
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

    /** Another person has taken the item (QUE-2). */
    case TakenByAnother = 'takenByAnother';

    /** Only a failed item is tried again. */
    case NotFailed = 'notFailed';

    /** An import run from that source is still going. */
    case RunInProgress = 'runInProgress';

    /** The caller has no working address on that channel. */
    case NoWorkingChannel = 'noWorkingChannel';

    /** The setting is not a structured one and cannot be patched in place. */
    case NotStructured = 'notStructured';

    /** The range holds the caller's own address. Send confirmOwnAddress to block it anyway. */
    case OwnAddress = 'ownAddress';

    /** The person is already in another household. */
    case HouseholdConflict = 'householdConflict';

    /** The membership's plan does not allow a pause (MEM-8). */
    case PauseNotAllowed = 'pauseNotAllowed';

    /** Nobody does this to their own record: another person does (PRM-7, PRM-10). */
    case OwnRecord = 'ownRecord';

    /** The two records hold different dates of birth. Correct one of them, then merge (MEM-14, R74). */
    case DateOfBirthConflict = 'dateOfBirthConflict';

    /** The person is suspended already, and the suspension that holds stays as it is (MEM-10, R77). */
    case AlreadySuspended = 'alreadySuspended';

    /** The chat account is tied to another person already (SLK-2, R78). */
    case ChatAccountTaken = 'chatAccountTaken';

    /** Only a membership an admin assigned is ended this way; one that is paid for is canceled (MEM-11, MEM-9). */
    case NotAssigned = 'notAssigned';

    /** The person has no second factor set up, so there is nothing to reset (SEC-61). */
    case NoSecondFactor = 'noSecondFactor';

    /** A membership's end moves earlier, never later: it ended already, or the day asked is after the end it has (MEM-11). */
    case EndOnlyEarlier = 'endOnlyEarlier';

    /**
     * The kind of refusal this code is, so one code always leaves with one status.
     */
    public function kind(): RefusalKind
    {
        return match ($this) {
            self::Malformed => RefusalKind::Malformed,
            self::NoCredential => RefusalKind::NoCredential,
            self::PermissionMissing,
            self::ScopeExcludes,
            self::SecondFactorNeeded,
            self::FreshProofNeeded,
            self::AddressBlocked,
            self::RoleHolder => RefusalKind::Forbidden,
            self::NotFound => RefusalKind::NotFound,
            self::OverLimit => RefusalKind::RateLimited,
            self::RequestTooLarge => RefusalKind::TooLarge,
            self::Unexpected => RefusalKind::Unexpected,
            self::Unavailable => RefusalKind::Unavailable,
            self::NoProofAsked,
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
            self::PersonOnlyPermission,
            self::ExportPermissionNeeded,
            self::EndDateNeeded,
            self::InterfaceVersionMismatch,
            self::RealSystemInDevelopment,
            self::AddressRefused,
            self::NotSchedulable,
            self::NoWorkingChannel,
            self::NotStructured,
            self::OwnAddress,
            self::PauseNotAllowed,
            self::OwnRecord,
            self::NotAssigned,
            self::EndOnlyEarlier => RefusalKind::Rule,
            self::IdempotencyKeyReused,
            self::IdempotencyKeyInFlight,
            self::LastSystemAdmin,
            self::RoleStillHeld,
            self::RoleAlreadyHeld,
            self::StillDependedOn,
            self::TakenByAnother,
            self::NotFailed,
            self::RunInProgress,
            self::HouseholdConflict,
            self::DateOfBirthConflict,
            self::AlreadySuspended,
            self::ChatAccountTaken,
            self::NoSecondFactor => RefusalKind::Conflict,
        };
    }
}
