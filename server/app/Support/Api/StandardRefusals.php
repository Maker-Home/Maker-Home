<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\NoKeyYet;
use App\Http\Middleware\RequireIfMatch;
use App\Support\Refusal;

/**
 * The refusals the API layer itself gives, worded once (docs/design.md API-3).
 *
 * A devMessage leaves the server, so none of these says whether another record exists, and none
 * carries a query, a path or a secret.
 */
final class StandardRefusals
{
    /**
     * The request does not match the operation's specification.
     *
     * @param  array<string, string>  $fields  Each field at fault and what is wrong with it.
     * @param  string  $devMessage  What the developer is told, when more than the fields can say.
     */
    public static function invalidArgument(array $fields = [], string $devMessage = 'The request does not match the specification of the operation; fields names what is at fault.'): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, 'Some fields aren\'t valid. Check them and try again.', $devMessage, $fields);
    }

    /**
     * No credential came with a call that needs one, or the one that came is unknown, ended or run out.
     */
    public static function noCredential(): Refusal
    {
        return new Refusal(
            RefusalCode::NoCredential,
            'Please sign in again.',
            'The operation needs a credential: a token in Authorization: Bearer, or a key in MH-Integration-Key. None came, or the one that came is unknown, ended or run out.',
        );
    }

    /**
     * A key alone called an operation that does not yet record a key as the one who did it, which it
     * will (PRM-14, API-22): until then it is called with a person's token. Answered by {@see NoKeyYet}.
     */
    public static function noKeyYet(): Refusal
    {
        return new Refusal(
            RefusalCode::NoCredential,
            'A key can\'t do this yet. Sign in as a person to do it.',
            'This operation records who did it by a person alone for now, so a key that calls alone is answered noCredential here until it records the key. Call it with a person\'s token.',
        );
    }

    /**
     * The caller does not hold the permission the operation requires; the answer names it in its own field,
     * and the devMessage names it too (PRM-8, R238).
     *
     * @param  Permission|string  $permission  The permission required, or the key a route's form worked out
     *                                         that no case of the catalogue is, which nobody holds.
     */
    public static function permissionMissing(Permission|string $permission): Refusal
    {
        $key = $permission instanceof Permission ? $permission->value : $permission;

        return new Refusal(
            RefusalCode::PermissionMissing,
            'You do not have permission to do that.',
            'The operation requires the permission '.$key.', which the caller does not hold.',
            permission: $permission,
        );
    }

    /**
     * The caller lacks the permission, which a certification of theirs would give were it not run out:
     * expired or lapsed (docs/design.md CERT-6, PRM-8).
     *
     * @param  Permission  $permission  The permission missing.
     * @param  string  $certification  The certification's name.
     */
    public static function permissionMissingWhileRunOut(Permission $permission, string $certification): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionMissing,
            "You can't do this while {$certification} has expired. Renew it to carry on.",
            'The operation requires the permission '.$permission->value.', which the caller does not hold.',
            permission: $permission,
        );
    }

    /**
     * The caller lacks the permission, which a certification of theirs would give were it not revoked
     * (docs/design.md CERT-9, PRM-8).
     *
     * @param  Permission  $permission  The permission missing.
     * @param  string  $certification  The certification's name.
     */
    public static function permissionMissingSinceRevoked(Permission $permission, string $certification): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionMissing,
            "You can't do this since {$certification} was revoked.",
            'The operation requires the permission '.$permission->value.', which the caller does not hold.',
            permission: $permission,
        );
    }

    /**
     * The caller lacks the permission, which a role of theirs would give were a certification it needs
     * counting for them (docs/design.md PRM-7, PRM-8): its words say that it was revoked, that they do not
     * hold it, or that it has expired.
     *
     * @param  Permission  $permission  The permission missing.
     * @param  string  $certification  The certification's name.
     * @param  bool  $revoked  Whether their holding of it was revoked.
     * @param  bool  $neverHeld  Whether they hold none of it to renew.
     */
    public static function permissionMissingWhileRoleNeeds(Permission $permission, string $certification, bool $revoked, bool $neverHeld): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionMissing,
            match (true) {
                $revoked => "You can't do this since your {$certification} was revoked.",
                $neverHeld => "You can't do this until you hold {$certification}.",
                default => "You can't do this while your {$certification} has expired. Renew it to carry on.",
            },
            'The operation requires the permission '.$permission->value.', which the caller does not hold.',
            permission: $permission,
        );
    }

    /**
     * The one refusal at the records (docs/design.md SEC-10, PRM-8): the caller does not hold the permission for
     * what the request names, which is answered alike whether the record is not theirs or does not exist, so the
     * two bodies are equal but for the request id. The key it names is worked out from what the operation
     * declares and what the caller holds, never from a record, and is never one the caller holds.
     *
     * @param  Permission|string  $key  The permission the caller does not hold.
     */
    public static function recordRefused(Permission|string $key): Refusal
    {
        $named = $key instanceof Permission ? $key->value : $key;

        return new Refusal(
            RefusalCode::PermissionMissing,
            'You can\'t do that, or it doesn\'t exist.',
            'The caller does not hold the permission '.$named.' for what the request names, or a record it names does not exist.',
            permission: $key,
        );
    }

    /**
     * The token's scope does not include the operation (API-24).
     */
    public static function scopeExcludes(): Refusal
    {
        return new Refusal(
            RefusalCode::ScopeExcludes,
            'That cannot be done from here.',
            "The token's scope does not include the operation.",
        );
    }

    /**
     * The operation asks for a reauthentication and none that counts came (SEC-59).
     */
    public static function reauthenticationNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::ReauthenticationNeeded,
            'Please confirm it is you, then try again.',
            'The operation asks for a reauthentication, and the token carries none that counts. Ask for one with requestReauthentication.',
        );
    }

    /**
     * The record does not exist, answered to a caller permitted to reach it where it is not there (SEC-10). A
     * caller who is not permitted is refused at the records ({@see self::recordRefused()}) whether or not it exists.
     */
    public static function notFound(): Refusal
    {
        return new Refusal(
            RefusalCode::NotFound,
            'That was not found.',
            'No record with that id can be reached with this credential.',
        );
    }

    /**
     * The caller's address is blocked (SEC-7).
     */
    public static function addressBlocked(): Refusal
    {
        return new Refusal(
            RefusalCode::AddressBlocked,
            'Requests from your network are blocked for now.',
            'The address the request came from is blocked.',
        );
    }

    /**
     * A request over plain HTTP that is not one the server takes there (SEC-68): not one of the three
     * calls, or one of them from a caller that is not a working key of legacy hardware, alone, from the
     * building's network, while the setting allows it.
     */
    public static function httpsRequired(): Refusal
    {
        return new Refusal(
            RefusalCode::HttpsRequired,
            'This can\'t be done over plain HTTP.',
            'Over plain HTTP the server takes three calls and no other: the access check, the read of who is calling and the health report. It takes them only from a working key of legacy hardware, alone, from the building\'s network, while the setting legacyHardwarePlainHttpEnabled is on.',
        );
    }

    /**
     * A key called from outside the networks it may be used from (API-22, SEC-60).
     */
    public static function addressNotAllowed(): Refusal
    {
        return new Refusal(
            RefusalCode::AddressNotAllowed,
            'This key may not be used from this network.',
            'The key\'s allowed networks do not hold the address it was held to. The building\'s network holds only a connection straight from it, never through the tunnel. The key is kept.',
        );
    }

    /**
     * The request is larger than one request may be (SEC-17, SEC-48).
     *
     * @param  ?int  $limitBytes  The largest request accepted, in bytes, when the refusing step knows it.
     */
    public static function requestTooLarge(?int $limitBytes = null): Refusal
    {
        return new Refusal(
            RefusalCode::RequestTooLarge,
            'What was sent is too large.',
            $limitBytes === null ? 'The request is larger than the server accepts.' : "The request is larger than the server accepts: {$limitBytes} bytes at most.",
        );
    }

    /**
     * The Idempotency-Key was used before with a different request.
     */
    public static function idempotencyKeyReused(): Refusal
    {
        return new Refusal(
            RefusalCode::IdempotencyKeyReused,
            'That was already sent with different details.',
            'This Idempotency-Key was used before with a different request. A new request takes a new key.',
        );
    }

    /**
     * The write changes a record, or acts on one the caller was shown, the caller is given the record, and no
     * `If-Match` came with it (API-26): nothing is done. Answered by {@see IfMatchCheck}.
     */
    public static function ifMatchNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::IfMatchNeeded,
            'Open it first, then save.',
            'The operation changes a record the caller is given, and is refused without If-Match: read the record and send its etag, or the etag the last write of it answered.',
            [RequireIfMatch::HEADER => 'The operation takes the record\'s etag.'],
        );
    }

    /**
     * The record, as the caller now reads it, has another version tag than the one `If-Match` sent (API-26):
     * someone saved it since, and nothing is written. Answered by {@see IfMatchCheck}.
     */
    public static function changedSinceRead(): Refusal
    {
        return new Refusal(
            RefusalCode::ChangedSinceRead,
            'Someone changed this since you opened it. Open it again and make your change there.',
            'The record has changed since the etag sent in If-Match was read, so nothing was written. Read it again, and send the change with its new etag.',
        );
    }

    /**
     * The `If-Match` sent by a caller who is given the record is not one tag as a record carries it (API-26):
     * `*`, a list of tags, a weak tag or a value of another form. Answered by {@see IfMatchCheck}.
     */
    public static function ifMatchMalformed(): Refusal
    {
        return self::invalidArgument([RequireIfMatch::HEADER => 'Send one etag, exactly as the record carries it.'], 'If-Match takes one etag, exactly as the record\'s etag field or ETag header gives it: never *, a list of tags or a weak tag.');
    }

    /**
     * The operation is refused without an Idempotency-Key, and none came (API-4).
     */
    public static function idempotencyKeyNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::IdempotencyKeyNeeded,
            'Some fields aren\'t valid. Check them and try again.',
            'The operation is refused without an Idempotency-Key header, so that a repeat of the call does it once. Send a new key with each new request, and the same key with a repeat of it.',
            [KeepIdempotency::HEADER => 'The operation takes an idempotency key.'],
        );
    }

    /**
     * A request with this Idempotency-Key is still being answered.
     */
    public static function idempotencyKeyInFlight(): Refusal
    {
        return new Refusal(
            RefusalCode::IdempotencyKeyInFlight,
            'That is still being done. Please try again shortly.',
            'A request with this Idempotency-Key is still being answered. Send it again shortly.',
        );
    }

    /**
     * The database stopped a write because other calls were changing the same records at the same moment, and
     * running it again did not get it done, or it waited for a lock longer than a call waits (API-28). Answered
     * with `Retry-After`.
     */
    public static function busy(): Refusal
    {
        return new Refusal(
            RefusalCode::Unavailable,
            'That could not be done just now. Please try again in a moment.',
            'Other calls were changing the same records at the same moment. Retry-After gives the seconds to wait.',
        );
    }

    /**
     * The caller is over a rate limit (SEC-7).
     */
    public static function overLimit(): Refusal
    {
        return new Refusal(
            RefusalCode::OverLimit,
            'Too many attempts. Please wait a moment and try again.',
            'The caller is over the rate limit of this operation\'s class. Retry-After gives the seconds to wait.',
        );
    }
}
