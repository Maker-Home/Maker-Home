<?php

declare(strict_types=1);

namespace App\Services\FrontendReauthentication;

use App\Contracts\PathRecordResolver;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Support\FrontendReauthentication\AskedReauthentication;
use App\Support\PublicId;

/**
 * Resolves `reauthenticationId` in a path (docs/design.md SEC-10, SEC-59): a reauthentication by its public id, with the
 * person whose sign-in session asked for it. A reauthentication is found whether it waits, was given or ran out,
 * since a second press of a reauthentication just given is answered as the first: whether it can still be given,
 * and by this browser, is the reauthentication's flow to answer. An id of the wrong shape, or one that names no
 * reauthentication, is not found.
 */
final readonly class ReauthenticationPathResolver implements PathRecordResolver
{
    /**
     * The reauthentication an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AskedReauthentication
    {
        if (! PublicId::fromText($value) instanceof PublicId) {
            return null;
        }
        $reauthentication = Reauthentication::query()->where('public_id', $value)->first();
        $session = $reauthentication === null ? null : SignInSession::query()->whereKey($reauthentication->sign_in_session_id)->first();

        return $reauthentication === null || $session === null ? null : new AskedReauthentication($reauthentication, $session->personKey());
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
