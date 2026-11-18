<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Services\Access\CredentialResolvers;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;

/**
 * What finds whose one type of credential is, and uses it (docs/design.md ACC-4, ACC-5, SEC-10, LOG-3):
 * the part that owns a type implements one and adds it to {@see CredentialResolvers} under that type.
 *
 * {@see resolve()} answers whose the text is. Text that is no credential of the type, one never made and
 * one that belongs to nobody are each answered null, alike, so nobody can tell them apart by the answer
 * or by the time it takes: a resolver does the same work whether or not the text is one. A credential
 * that is a person's and does not work at the moment asked is answered either null, as nobody's, or as
 * that person's with the reason it does not work, as the type's own rules say; a reason so answered is
 * one of a credential alone, which the one decider answers. It writes nothing.
 *
 * {@see useOnce()} is the step that uses a credential the check is about to decide on, called in the
 * check's own transaction, once, for a credential that resolved to a person who stands and works: a type
 * whose credential may be used once claims it there, so of two checks of it only one wins; a type whose
 * credential is the same every time uses it with nothing to write.
 *
 * What was shown is a secret: a resolver never logs it, keeps it, passes it to a job or puts it in an
 * exception's message.
 */
interface CredentialResolver
{
    /**
     * Whose the text shown is, if it is a credential of this type.
     *
     * @param  string  $presented  What the reader was shown, exactly as it was scanned but for the line ending.
     * @param  \DateTimeImmutable  $at  The moment it was shown, in UTC.
     * @return ?ResolvedCredential Null for any text that is not a credential of this type of a person;
     *                             the person's, with a reason, for one of theirs that does not work then.
     *
     * @throws \InvalidArgumentException When no text was shown, with nothing of the text in its message.
     */
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential;

    /**
     * Use a credential this resolver answered, once, in the check's transaction.
     *
     * @param  ResolvedCredential  $credential  What {@see resolve()} answered, with no reason.
     * @param  \DateTimeImmutable  $at  The moment of the check, in UTC.
     * @param  bool  $tellsNotice  Whether a notice this use tells is told now; false keeps it owed, for the
     *                             next use that tells it, where the caller shows no reader's display.
     * @return CredentialUse Used, with what an allowed answer also tells, nothing where the notice is kept
     *                       owed; or refused, for a reason of a credential, where another check used it first.
     *
     * @throws \InvalidArgumentException When the credential is not one this resolver answered as working.
     */
    public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse;
}
