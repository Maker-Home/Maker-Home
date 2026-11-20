<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Services\Access\CredentialScan;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * Whose badge a code scanned at the onboarding desk is (docs/design.md MEM-22, ACC-5, ACC-28, SEC-7,
 * SEC-10): an admin scans the badge a new member shows on their phone, and this finds the person.
 *
 * It takes a badge's code alone. A text that belongs to nobody, or that is a credential of any other type
 * (a class pass, an access card's number, a printed code), is answered as a code that belongs to nobody.
 * Every refusal here is of a type that fails, so the check-in class's failure limit counts it on the way
 * out, and past its number every scan of the caller is refused until the minute ends, before the code is
 * looked at.
 *
 * The text goes to {@see CredentialScan} alone, inside a transaction, which claims a badge's code once:
 * the same code shown again is answered as used already. The scan keeps the notice of a new phone owed, for
 * the member's next badge-in at a reader. Nothing else is written. The one decider of entry
 * ({@see AccessDecision}) is not asked, since this says who the person is and never whether they may come
 * in. Nothing of the text is kept, logged or put in a refusal.
 */
final readonly class PersonIdentifications
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the scan runs in. Its default connection is asked at each call.
     * @param  CredentialScan  $scan  Whose the text is, and its use.
     * @param  ClockInterface  $clock  The moment of the scan.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CredentialScan $scan,
        private ClockInterface $clock,
    ) {}

    /**
     * The person whose badge a scanned code is, with the code used once.
     *
     * @param  string  $presented  The text as it was scanned, a secret.
     * @return Person|Refusal A refusal: `credentialNotAccepted` with its reason.
     */
    public function personOf(#[\SensitiveParameter] string $presented): Person|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($presented): Person|Refusal {
            $scanned = $this->scan->scan($presented, $this->clock->now(), false, [AccessCredentialType::Badge]);
            if ($scanned->person === null || $scanned->type !== AccessCredentialType::Badge) {
                return self::notAccepted(CredentialNotAcceptedReason::CredentialUnknown);
            }
            if ($scanned->refusal !== null) {
                return self::notAccepted(CredentialNotAcceptedReason::of($scanned->refusal));
            }

            return $scanned->person;
        });
    }

    /**
     * The refusal of a code not taken as anyone's, which names nobody, in the words of the onboarding desk.
     *
     * @param  CredentialNotAcceptedReason  $reason  Why.
     */
    private static function notAccepted(CredentialNotAcceptedReason $reason): Refusal
    {
        $words = match ($reason) {
            CredentialNotAcceptedReason::CredentialUnknown => 'This code is not known. Ask them to open their badge and show it again, or find them by name.',
            CredentialNotAcceptedReason::BadgeExpired => 'This badge code has run out. Ask them to open their badge again.',
            CredentialNotAcceptedReason::BadgeReplayed => 'This badge code was used already. Ask them to show the new code on their badge.',
            CredentialNotAcceptedReason::EnrollmentRevoked => 'This badge is from a phone that is no longer set up. Find them by name.',
        };

        return new Refusal(RefusalCode::CredentialNotAccepted, $words, 'The scanned code was not accepted; reason says why.', reason: $reason);
    }
}
