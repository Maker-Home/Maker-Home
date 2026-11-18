<?php

declare(strict_types=1);

namespace App\Services\Badges;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;
use App\Support\Badges\BadgeCode;
use App\Support\PublicIdGenerator;

/**
 * Whose a scanned text is, as a badge's code, and its use once (docs/design.md ACC-5, ACC-28, SEC-10,
 * LOG-3). It answers that and decides nothing else, leaving to the check whether the person still stands
 * and to the one decider whether they may come in.
 *
 * For any text, in this order:
 *
 * 1. The text is read as a code, and the enrollment it names is read. A text that is no code reads a
 *    random id in its place, so every text costs one read.
 * 2. The signature is verified against the enrollment's key, or against a fixed key where no enrollment
 *    was found, so every text costs one verification. No enrollment, a signature that fails, or a code
 *    that names another person than the enrollment's is nobody's: null, as any text that is no code.
 * 3. A code signed by a revoked enrollment is the person's, refused as `enrollmentRevoked`.
 * 4. A code made more than {@see BadgeCode::OLDEST_SECONDS} seconds before the moment or more than
 *    {@see BadgeCode::AHEAD_SECONDS} after it is the person's, refused as `badgeExpired`.
 * 5. Using it ({@see useOnce()}) claims the code's moment for its enrollment in the check's transaction:
 *    a code whose moment, or a later one, was accepted already is refused as `badgeReplayed`, and the
 *    enrollment's first accepted code tells that a new phone is enrolled. A caller with no reader's
 *    display, a check-in at a class, keeps that notice owed, and the next code that tells it does.
 *
 * It writes nothing in {@see resolve()}, and logs nothing of the text.
 */
final readonly class BadgeResolver implements CredentialResolver
{
    /**
     * The key a signature is verified against where no enrollment was found: a fixed Ed25519 public key
     * whose private key nobody keeps, so the work is the same and nothing verifies.
     */
    private const string NOBODYS_KEY = '197f6b23e16c8532c6abc838facd5ea789be0c76b2920334039bfa8b3d368d61';

    /**
     * @param  BadgeEnrollments  $enrollments  The enrollments.
     * @param  PublicIdGenerator  $ids  The random id read for a text that is no code.
     */
    public function __construct(
        private BadgeEnrollments $enrollments,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * The badge's code a text is, at a moment.
     *
     * @param  string  $presented  The text exactly as it was shown, not empty.
     * @param  \DateTimeImmutable  $at  The moment it was shown.
     * @return ?ResolvedCredential Null for any text that is not a code a person's enrollment signed; the
     *                             person's, with `enrollmentRevoked` or `badgeExpired`, for one that does
     *                             not work then.
     *
     * @throws \InvalidArgumentException When the text is empty.
     * @throws \LogicException When there is no key or no signature to verify, which cannot be.
     */
    #[\Override]
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
    {
        if ($presented === '') {
            throw new \InvalidArgumentException('An empty text is no credential.');
        }
        $code = BadgeCode::parse($presented);
        $enrollment = $this->enrollments->forCheck($code === null ? $this->ids->next()->value : $code->enrollmentId);
        $key = $enrollment === null ? (string) hex2bin(self::NOBODYS_KEY) : $enrollment->publicKey;
        $signature = $code === null ? str_repeat("\0", BadgeCode::SIGNATURE_BYTES) : $code->signature;
        if ($key === '' || $signature === '') {
            throw new \LogicException('A signature is always verified against a key.');
        }
        $signed = sodium_crypto_sign_verify_detached($signature, $code === null ? $presented : $code->payload, $key);
        if ($code === null || $enrollment === null || ! $signed || ! hash_equals($enrollment->personId->value, $code->personId)) {
            return null;
        }
        $refusal = match (true) {
            $enrollment->revokedAt !== null => AccessReason::EnrollmentRevoked,
            ! $code->isFreshAt($at) => AccessReason::BadgeExpired,
            default => null,
        };

        return new ResolvedCredential(AccessCredentialType::Badge, $enrollment->personId, $refusal, $enrollment->key, $code->issuedAt());
    }

    /**
     * Use a badge's code once: claim its moment for its enrollment, in the check's transaction.
     *
     * @param  ResolvedCredential  $credential  The code as resolved, with no reason.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     * @param  bool  $tellsNotice  Whether the notice of a new phone is told now; false keeps it owed.
     * @return CredentialUse Used, telling that a new phone is enrolled at the first accepted code that tells
     *                       it; refused as `badgeReplayed` where the code, or a later one, was accepted already.
     *
     * @throws \InvalidArgumentException When the credential is not a badge's code that resolved as working.
     */
    #[\Override]
    public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse
    {
        if ($credential->type !== AccessCredentialType::Badge || $credential->refusal !== null || $credential->credentialKey === null || $credential->issuedAt === null) {
            throw new \InvalidArgumentException('Only a badge\'s code that works is used here.');
        }
        $claimed = $this->enrollments->claimUse($credential->credentialKey, $credential->issuedAt, $at, $tellsNotice);

        return match ($claimed) {
            null => CredentialUse::refused(AccessReason::BadgeReplayed),
            true => CredentialUse::used(AccessNotice::NewPhoneEnrolled),
            false => CredentialUse::used(),
        };
    }
}
