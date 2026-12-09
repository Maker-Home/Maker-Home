<?php

declare(strict_types=1);

namespace App\Support\EventGround;

/**
 * Terms for registering and canceling as they are stated (docs/design.md EVT-1, EVT-7): the hours of the
 * full refund, the share after them and the hours before the start at which registration closes, each a
 * number or null for the organization's setting. A course states those its classes start with, and a
 * change states those sent, each with whether it was sent.
 */
final readonly class StatedTerms
{
    /** The field of the hours of the full refund, as the API names it. */
    public const string CANCEL_HOURS = 'cancelHoursBefore';

    /** The field of the share after them. */
    public const string REFUND_PERCENT = 'refundPercentAfter';

    /** The field of the hours registration closes before the start. */
    public const string CLOSES_HOURS = 'registrationClosesHoursBefore';

    /**
     * @param  ?int  $cancelHoursBefore  The hours before the first meeting until which a cancel gives back everything; null for the setting.
     * @param  ?int  $refundPercentAfter  The share given back after that, in whole percent; null for the setting.
     * @param  ?int  $registrationClosesHoursBefore  The hours before the first meeting at which registration closes; null for the setting.
     * @param  list<string>  $sent  The fields sent, for a change; every field for terms as they stand.
     */
    public function __construct(
        public ?int $cancelHoursBefore = null,
        public ?int $refundPercentAfter = null,
        public ?int $registrationClosesHoursBefore = null,
        public array $sent = [self::CANCEL_HOURS, self::REFUND_PERCENT, self::CLOSES_HOURS],
    ) {}

    /**
     * Terms from the fields sent, each by the API's name.
     *
     * @param  array<string, ?int>  $fields  Each field sent, a number or null.
     */
    public static function fromFields(array $fields): self
    {
        return new self($fields[self::CANCEL_HOURS] ?? null, $fields[self::REFUND_PERCENT] ?? null, $fields[self::CLOSES_HOURS] ?? null, array_keys($fields));
    }

    /**
     * Whether a field was sent.
     *
     * @param  string  $field  One of the three fields.
     */
    public function has(string $field): bool
    {
        return in_array($field, $this->sent, true);
    }

    /**
     * Whether any field was sent.
     */
    public function sendsAny(): bool
    {
        return $this->sent !== [];
    }
}
