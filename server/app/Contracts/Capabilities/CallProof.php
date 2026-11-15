<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\CallProofVerdict;

/**
 * What a receiver found when it proved a call (docs/design.md SEC-26, PAY-54), and the record the call
 * is about: the key its calls are ordered and held by. The key is the plugin's own, such as the id of
 * a subscription at the outside system; a call that is about no one record names itself. A proven call
 * may carry the short answer the door answers it with ({@see CallAnswer}); every other is answered with no
 * body. A proven call may also carry the sender's own id for it, such as an event's id, read from the
 * proven call where its sender gives one: a call that arrives again with that id, the sender's retry or a
 * recorded call played again inside its window, is answered as taken and is neither stored nor worked
 * again. A call to be asked back may say that its signature verified though its sender is still to be
 * asked, as a subscription confirmation that is signed does: the door stores such a call whatever the
 * count of unproven calls from its address, since it has proven itself as far as it can (R204).
 */
final readonly class CallProof
{
    /** The most characters a record's key has. */
    public const int RECORD_KEY_MAX_LENGTH = 200;

    /** The most characters a sender's id for a call has. */
    public const int SENDER_CALL_ID_MAX_LENGTH = 200;

    /**
     * @param  CallProofVerdict  $verdict  What it found.
     * @param  ?string  $recordKey  The record the call is about; given unless the call is refused.
     * @param  ?string  $reason  Why it was refused, in words that carry nothing of the call.
     * @param  ?CallAnswer  $answer  What the door answers a proven call with; null for no body.
     * @param  ?string  $senderCallId  The sender's own id for a proven call; null where it gives none.
     * @param  bool  $signed  For a call to be asked back: whether its signature verified.
     *
     * @throws PluginNonsense When a key is missing, empty or too long, a refusal gives no reason, or a
     *                        sender's id is empty or too long.
     */
    private function __construct(
        public CallProofVerdict $verdict,
        public ?string $recordKey,
        public ?string $reason,
        public ?CallAnswer $answer = null,
        public ?string $senderCallId = null,
        public bool $signed = false,
    ) {
        if ($senderCallId !== null && (trim($senderCallId) === '' || mb_strlen($senderCallId) > self::SENDER_CALL_ID_MAX_LENGTH)) {
            throw new PluginNonsense('A sender\'s id for a call has 1 to '.self::SENDER_CALL_ID_MAX_LENGTH.' characters.');
        }
        if ($verdict === CallProofVerdict::Refused) {
            if ($reason === null || trim($reason) === '') {
                throw new PluginNonsense('A refused call says why.');
            }

            return;
        }
        if ($recordKey === null || trim($recordKey) === '' || mb_strlen($recordKey) > self::RECORD_KEY_MAX_LENGTH) {
            throw new PluginNonsense('A call that is not refused names its record in 1 to '.self::RECORD_KEY_MAX_LENGTH.' characters.');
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
     * @param  ?string  $senderCallId  The sender's own id for the call, the same each time it sends that
     *                                 call, read from the proven call; null where the sender gives none.
     * @param  string  $answerType  The type the answer is sent as, one of {@see CallAnswer::TYPES}: plain
     *                              text unless the sender reads another.
     *
     * @throws PluginNonsense When the text is not such a text, its type is not one of the list, or the id
     *                        is empty or too long.
     */
    public static function proven(string $recordKey, ?string $answerText = null, ?string $senderCallId = null, string $answerType = CallAnswer::CONTENT_TYPE): self
    {
        return new self(CallProofVerdict::Proven, $recordKey, null, $answerText === null ? null : new CallAnswer($answerText, $answerType), $senderCallId);
    }

    /**
     * The call can be proven only by asking its sender back. The key is read from a call nobody has
     * proven yet, so a key that is empty or too long is the caller's doing, not the plugin's: the call
     * is refused, and is no fault of the plugin's (SEC-26).
     *
     * @param  string  $recordKey  The record it says it is about, read from the unproven call.
     * @param  bool  $signed  Whether the call's signature verified, its sender being still to be asked.
     */
    public static function askBack(string $recordKey, bool $signed = false): self
    {
        if (trim($recordKey) === '' || mb_strlen($recordKey) > self::RECORD_KEY_MAX_LENGTH) {
            return self::refused('It names no record in 1 to '.self::RECORD_KEY_MAX_LENGTH.' characters.');
        }

        return new self(CallProofVerdict::AskBack, $recordKey, null, null, null, $signed);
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
