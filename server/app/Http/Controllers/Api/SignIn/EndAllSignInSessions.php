<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use Illuminate\Database\ConnectionInterface;

/**
 * Sign the person out everywhere (docs/design.md SEC-21, D177, ACC-28, R30): every browser's sign-in
 * session ends, the one the call was made from included, and every token under each with it, and every
 * phone enrolled for their badge is revoked in the same transaction. Their personal tokens go on; each
 * is revoked by itself.
 */
final readonly class EndAllSignInSessions
{
    /**
     * @param  SignInSessions  $sessions  The sessions.
     * @param  BadgeEnrollments  $enrollments  Revokes the person's phones.
     * @param  ConnectionInterface  $database  The one transaction.
     */
    public function __construct(
        private SignInSessions $sessions,
        private BadgeEnrollments $enrollments,
        private ConnectionInterface $database,
    ) {}

    /**
     * End them.
     *
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     */
    public function __invoke(Person $personId): null
    {
        $this->database->transaction(function () use ($personId): void {
            $this->sessions->endBrowserSessionsOf($personId, SignInSessionEnd::SignedOutEverywhere);
            $this->enrollments->revokeEveryOf($personId);
        });

        return null;
    }
}
