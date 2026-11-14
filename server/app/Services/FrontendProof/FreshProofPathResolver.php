<?php

declare(strict_types=1);

namespace App\Services\FrontendProof;

use App\Contracts\PathRecordResolver;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Support\FrontendProof\AskedProof;
use App\Support\PublicId;

/**
 * Resolves `freshProofId` in a path (docs/design.md SEC-10, SEC-59): a proof by its public id, with the
 * person whose sign-in session asked for it. A proof is found whether it waits, was given or ran out,
 * since a second press of a proof just given is answered as the first: whether it can still be given,
 * and by this browser, is the proof's flow to answer. An id of the wrong shape, or one that names no
 * proof, is not found.
 */
final readonly class FreshProofPathResolver implements PathRecordResolver
{
    /**
     * The proof an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AskedProof
    {
        if (! PublicId::fromText($value) instanceof PublicId) {
            return null;
        }
        $proof = FreshProof::query()->where('public_id', $value)->first();
        $session = $proof === null ? null : SignInSession::query()->whereKey($proof->sign_in_session_id)->first();

        return $proof === null || $session === null ? null : new AskedProof($proof, $session->personKey());
    }
}
