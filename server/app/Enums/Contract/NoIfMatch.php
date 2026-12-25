<?php

declare(strict_types=1);

namespace App\Enums\Contract;

/**
 * Why a write takes no `If-Match` (API-26): each write that changes no record a caller was
 * shown, or acts on none, declares one of these on its route. The contract writes it as `none` in
 * `x-ifMatch`. Each reason stands only on the writes it is true of, which the walk of the routes holds.
 */
enum NoIfMatch: string
{
    /**
     * A POST that makes a new record, such as a registration, a note or a signature, whose body names the
     * version signed. Nothing is overwritten, and the idempotency key guards a repeat (API-4). A PUT that makes
     * the record at the address its name gives takes it too: the upload of a hardware release.
     */
    case MakesRecord = 'makesRecord';

    /**
     * A row added to a set whose order does not matter, by a POST to the set, or taken from one or set in it,
     * by a PUT or a DELETE of its id: a guardian, a file of a document, an access card.
     */
    case SetMember = 'setMember';

    /** An act that depends on nothing the caller was shown: a preview, a test send, a retry. Never a PATCH. */
    case SafeToRepeat = 'safeToRepeat';

    /** A step whose path names no record by an id or as the caller's current one: a step of signing in, the access check. */
    case NamesNoRecord = 'namesNoRecord';

    /**
     * An act on the caller's own credential, by an operation built in for its caller alone or a first-party one:
     * setting their own password, answering a reauthentication, ending their own token or link's session.
     */
    case OwnCredential = 'ownCredential';

    /**
     * A PUT, a PATCH or a DELETE that sets or clears a whole value where the last write wins: the organization's
     * logo, the health a piece of hardware reports, a client's own data on a person.
     */
    case LastWriteWins = 'lastWriteWins';

    /**
     * A batch that changes several records at once, each request of it carrying in its body the tag its record
     * was drawn with, which the operation holds it to, as Google's guide has a batch carry its requests (AIP-234).
     */
    case TagsInBody = 'tagsInBody';
}
