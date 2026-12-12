<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Api\Caller;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;

/**
 * Sign the person out everywhere (docs/design.md SEC-21, D177, ACC-28, R30): every browser's sign-in
 * session ends, the one the call was made from included, and every token under each with it, and every
 * phone enrolled for their badge is revoked in the same transaction. Their personal tokens go on; each
 * is revoked by itself. When the caller is not the person the path names, each session is recorded as
 * ended by an admin (API-18).
 */
final readonly class EndAllSignInSessions
{
    /**
     * @param  SignInSessionRepository  $sessions  The sessions.
     * @param  BadgeEnrollments  $enrollments  Revokes the person's phones.
     * @param  ConnectionResolverInterface  $connections  The one transaction. Its default connection is asked at each call.
     */
    public function __construct(
        private SignInSessionRepository $sessions,
        private BadgeEnrollments $enrollments,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * End them.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     */
    public function __invoke(Request $request, Person $personId): null
    {
        $reason = Caller::of($request)->personId?->value === $personId->public_id ? SignInSessionEnd::SignedOutEverywhere : SignInSessionEnd::EndedByAdmin;
        $this->connections->connection()->transaction(function () use ($personId, $reason): void {
            $this->sessions->endPersonBrowserSessions($personId, $reason);
            $this->enrollments->revokeEveryOf($personId);
        });

        return null;
    }
}
