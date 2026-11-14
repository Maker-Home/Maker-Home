<?php

declare(strict_types=1);

namespace App\Services\PrintedCodes;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialKind;
use App\Support\Access\ResolvedCredential;

/**
 * Whose a scanned text is, as a printed code (docs/design.md ACC-4, SEC-10, LOG-3): the person a working
 * code names now, or nobody. It answers that and decides nothing else, leaving to the check whether that
 * person still stands and to the one decider whether they may come in. Every text costs one read by the
 * fingerprint, whatever its shape, so a text of another shape, a code never made and a revoked code are
 * told apart by nothing. It writes nothing and logs nothing of the text.
 */
final readonly class PrintedCodeResolver implements CredentialResolver
{
    /**
     * @param  PrintedCodes  $codes  Finds whose a code is.
     */
    public function __construct(private PrintedCodes $codes) {}

    /**
     * The printed code a text is, at a moment.
     *
     * @param  string  $presented  The text exactly as it was shown, not empty.
     * @param  \DateTimeImmutable  $at  The moment it was shown.
     * @return ?ResolvedCredential Null for any text that is not a printed code working at that moment.
     *
     * @throws \InvalidArgumentException When the text is empty.
     */
    #[\Override]
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
    {
        if ($presented === '') {
            throw new \InvalidArgumentException('An empty text is no credential.');
        }
        $holder = $this->codes->holderAt($presented, $at);

        return $holder === null ? null : new ResolvedCredential(AccessCredentialKind::PrintedCode, $holder);
    }
}
