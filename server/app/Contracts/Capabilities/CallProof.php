<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\CallProofVerdict;

/**
 * What a receiver found when it proved a call (docs/design.md SEC-26, PAY-54), and the record the call
 * is about: the key its calls are ordered and held by. The key is the provider's own, such as the id of
 * a subscription at the outside system; a call that is about no one record names itself. A proven call
 * may carry the short text the door answers it with ({@see CallAnswer}); every other is answered with no
 * body.
 */
final readonly class CallProof
{
    /** The most characters a record's key has. */
    public const int RECORD_KEY_MAX_LENGTH = 200;

    /**
     * @param  CallProofVerdict  $verdict  What it found.
     * @param  ?string  $recordKey  The record the call is about; given unless the call is refused.
     * @param  ?string  $reason  Why it was refused, in words that carry nothing of the call.
     * @param  ?CallAnswer  $answer  What the door answers a proven call with; null for no body.
     *
     * @throws ProviderNonsense When a key is missing, empty or too long, or a refusal gives no reason.
     */
    private function __construct(
        public CallProofVerdict $verdict,
        public ?string $recordKey,
        public ?string $reason,
        public ?CallAnswer $answer = null,
    ) {
        if ($verdict === CallProofVerdict::Refused) {
            if ($reason === null || trim($reason) === '') {
                throw new ProviderNonsense('A refused call says why.');
            }

            return;
        }
        if ($recordKey === null || trim($recordKey) === '' || mb_strlen($recordKey) > self::RECORD_KEY_MAX_LENGTH) {
            throw new ProviderNonsense('A call that is not refused names its record in 1 to '.self::RECORD_KEY_MAX_LENGTH.' characters.');
        }
    }

    /**
     * The call is genuine.
     *
     * @param  string  $recordKey  The record it is about.
     * @param  ?string  $answerText  The text the door is to answer it with, when its sender reads the
     *                               answer and the receiver declares that it answers so: 1 to
     *                               {@see CallAnswer::MAX_LENGTH} printable ASCII characters; null for the
     *                               usual answer, with no body.
     *
     * @throws ProviderNonsense When the text is not such a text.
     */
    public static function proven(string $recordKey, ?string $answerText = null): self
    {
        return new self(CallProofVerdict::Proven, $recordKey, null, $answerText === null ? null : new CallAnswer($answerText));
    }

    /**
     * The call can be proven only by asking its sender back. The key is read from a call nobody has
     * proven yet, so a key that is empty or too long is the caller's doing, not the provider's: the call
     * is refused, and is no fault of the provider's (SEC-26).
     *
     * @param  string  $recordKey  The record it says it is about, read from the unproven call.
     */
    public static function askBack(string $recordKey): self
    {
        if (trim($recordKey) === '' || mb_strlen($recordKey) > self::RECORD_KEY_MAX_LENGTH) {
            return self::refused('It names no record in 1 to '.self::RECORD_KEY_MAX_LENGTH.' characters.');
        }

        return new self(CallProofVerdict::AskBack, $recordKey, null);
    }

    /**
     * The call is not genuine.
     *
     * @param  string  $reason  Why, in words that carry nothing of the call.
     */
    public static function refused(string $reason): self
    {
        return new self(CallProofVerdict::Refused, null, $reason);
    }
}
