<?php

declare(strict_types=1);

namespace App\Enums\Contract;

/**
 * Why a write takes no `If-Match` (docs/design.md API-26): each write that changes no record a caller was
 * shown, or acts on none, declares one of these on its route. The contract writes it as `none` in
 * `x-ifMatch`.
 */
enum NoIfMatch: string
{
    /**
     * A POST that makes a new record, such as a registration, a note or a signature, whose body names the
     * version signed. Nothing is overwritten, and the idempotency key guards a repeat (API-4).
     */
    case MakesRecord = 'makesRecord';

    /**
     * A row added to a set whose order does not matter, or taken from one, by its id: a guardian, a file of a
     * document, an access card.
     */
    case SetMember = 'setMember';

    /** An act that depends on nothing the caller was shown: a preview, a test send, a retry. */
    case SafeToRepeat = 'safeToRepeat';

    /** A step that names no record: a step of signing in, the caller's own credential, the access check. */
    case NamesNoRecord = 'namesNoRecord';

    /**
     * A batch that changes several records at once, each request of it carrying in its body the tag its record
     * was drawn with, which the operation holds it to, as Google's guide has a batch carry its requests (AIP-234).
     */
    case TagsInBody = 'tagsInBody';
}
