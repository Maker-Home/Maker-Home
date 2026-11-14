<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Services\Access\CredentialResolvers;
use App\Support\Access\ResolvedCredential;

/**
 * What finds whose one kind of credential is (docs/design.md ACC-4, SEC-10, LOG-3): the part that owns
 * a kind implements one and adds it to {@see CredentialResolvers} under that kind.
 *
 * Text that is no credential of the kind, one never made, one taken back and one that does not work at
 * the moment asked are each answered null, alike, so nobody can tell them apart by the answer or by the
 * time it takes: a resolver does the same work whether or not the text is one. It writes nothing. What
 * was shown is a secret: a resolver never logs it, keeps it, passes it to a job or puts it in an
 * exception's message.
 */
interface CredentialResolver
{
    /**
     * Whose the text shown is, if it is a credential of this kind that works at the moment.
     *
     * @param  string  $presented  What the reader was shown, exactly as it was scanned but for the line ending.
     * @param  \DateTimeImmutable  $at  The moment it was shown, in UTC.
     * @return ?ResolvedCredential Null for any text that is not a working credential of this kind then.
     *
     * @throws \InvalidArgumentException When no text was shown, with nothing of the text in its message.
     */
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential;
}
