<?php

declare(strict_types=1);

namespace Plugins\Twilio;

/**
 * What a delivery state Twilio posts means for the core (docs/design.md MSG-6), by its status and its
 * error code, as Twilio's pages on its states and its error codes give them. Only a failure is reported:
 * a state of `undelivered` or `failed`. Every other state, `sent` and `delivered` among them, reports
 * nothing, so states that arrive out of order, as Twilio says they may, change nothing.
 *
 * A failure is a bounce. It is for good where the number may no longer exist (30005) or is a landline
 * (30006). A number that opted out at Twilio (21610) is a stop as well as a passing bounce. A fault of the
 * sender's rather than the number's (30001 a queue overflow, 30007 filtered, 30034 a sender not
 * registered with the carriers, 30036 a validity period run out) is a passing bounce that an admin must
 * also hear of. Any other code, or none, is a passing bounce.
 */
final readonly class DeliveryFaults
{
    /** The states that are failures. */
    public const array FAILED = ['undelivered', 'failed'];

    /** The codes of a number that will not work again. */
    public const array FOR_GOOD = ['30005', '30006'];

    /** The code of a number that opted out at Twilio. */
    public const string OPTED_OUT = '21610';

    /** The codes of a fault of the sender's, not the number's. */
    public const array SENDER_AT_FAULT = ['30001', '30007', '30034', '30036'];

    /**
     * @param  bool  $permanent  Whether the bounce is for good.
     * @param  bool  $stops  Whether it is a stop at the number as well.
     * @param  bool  $senderAtFault  Whether an admin must hear of it, the sender being at fault.
     */
    private function __construct(
        public bool $permanent,
        public bool $stops,
        public bool $senderAtFault,
    ) {}

    /**
     * What a state means; null for a state that is not a failure.
     *
     * @param  string  $status  The state's `MessageStatus`.
     * @param  ?string  $code  Its `ErrorCode`; null where it carries none.
     */
    public static function of(string $status, ?string $code): ?self
    {
        if (! in_array($status, self::FAILED, true)) {
            return null;
        }

        return new self(in_array($code, self::FOR_GOOD, true), $code === self::OPTED_OUT, in_array($code, self::SENDER_AT_FAULT, true));
    }
}
