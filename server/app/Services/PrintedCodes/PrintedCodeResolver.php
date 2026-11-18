<?php

declare(strict_types=1);

namespace App\Services\PrintedCodes;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialType;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;

/**
 * Whose a scanned text is, as a printed code (docs/design.md ACC-4, SEC-10, LOG-3): the person a working
 * code names now, or nobody. It answers that and decides nothing else, leaving to the check whether that
 * person still stands and to the one decider whether they may come in. Every text costs one read by the
 * fingerprint, whatever its shape, so a text of another shape, a code never made and a revoked code are
 * told apart by nothing. A printed code is the same every time it is shown, so using it writes nothing.
 * It writes nothing and logs nothing of the text.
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

        return $holder === null ? null : new ResolvedCredential(AccessCredentialType::PrintedCode, $holder);
    }

    /**
     * Use a printed code: it may be shown again and again, so nothing is claimed and nothing is told.
     *
     * @param  ResolvedCredential  $credential  The code as resolved.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     * @param  bool  $tellsNotice  Whether a notice this use tells is told now. A printed code tells nothing, so this changes nothing.
     *
     * @throws \InvalidArgumentException When the credential is not a printed code.
     */
    #[\Override]
    public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse
    {
        if ($credential->type !== AccessCredentialType::PrintedCode) {
            throw new \InvalidArgumentException('Only a printed code is used here.');
        }

        return CredentialUse::used();
    }
}
