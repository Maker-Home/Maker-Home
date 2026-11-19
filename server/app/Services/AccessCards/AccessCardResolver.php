<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialType;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;

/**
 * Whose a scanned text is, as an access card's number (docs/design.md ACC-6, SEC-10, LOG-3): the person a
 * card assigned at that moment names now, or nobody. It answers that and decides nothing else, leaving to
 * the check whether that person still stands and to the one decider whether they may come in. Every text
 * costs one read by the digest, whatever its shape, so a text of another shape, a card never assigned and
 * an unassigned card are told apart by nothing. A card is the same every time it is shown, so using it
 * writes nothing. It writes nothing and logs nothing of the text.
 *
 * The access cards part adds it to the registry of resolvers under {@see AccessCredentialType::AccessCard}.
 * It is asked at every scan, as every resolver is, and what it found is used only where the reader's record
 * says it reads cards (ACC-24). The number is matched whatever zeros lead it and whatever case its
 * letters have, and in no other way: how a scanned number is compared is
 * {@see AccessCardNumbers::digestOf()} alone.
 */
final readonly class AccessCardResolver implements CredentialResolver
{
    /**
     * @param  AccessCards  $cards  Finds whose a card is.
     */
    public function __construct(private AccessCards $cards) {}

    /**
     * The access card a text is the number of, at a moment.
     *
     * @param  string  $presented  The text exactly as it was shown, not empty.
     * @param  \DateTimeImmutable  $at  The moment it was shown.
     * @return ?ResolvedCredential Null for any text that is not the number of a card assigned at that moment.
     *
     * @throws \InvalidArgumentException When the text is empty.
     */
    #[\Override]
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
    {
        if ($presented === '') {
            throw new \InvalidArgumentException('An empty text is no credential.');
        }
        $holder = $this->cards->holderAt($presented, $at);

        return $holder === null ? null : new ResolvedCredential(AccessCredentialType::AccessCard, $holder);
    }

    /**
     * Use a card: it may be shown again and again, so nothing is claimed and nothing is told.
     *
     * @param  ResolvedCredential  $credential  The card as resolved.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     * @param  bool  $tellsNotice  Whether a notice this use tells is told now. A card tells nothing, so this changes nothing.
     *
     * @throws \InvalidArgumentException When the credential is not an access card.
     */
    #[\Override]
    public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse
    {
        if ($credential->type !== AccessCredentialType::AccessCard) {
            throw new \InvalidArgumentException('Only an access card is used here.');
        }

        return CredentialUse::used();
    }
}
