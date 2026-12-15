<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * Terms for registering and canceling as they are stated (docs/design.md EVT-1, EVT-7): the hours of the
 * full refund, the cancellation fee after them and the hours before the start at which registration closes, each a
 * number or null for the organization's setting. A program states those its classes start with, and a
 * change states those sent, each with whether it was sent.
 */
final readonly class StatedTerms
{
    /** The field of the hours of the full refund, as the API names it. */
    public const string CANCEL_HOURS = 'cancelHoursBefore';

    /** The field of the cancellation fee after them. */
    public const string CANCELLATION_FEE = 'cancellationFeePercent';

    /** The field of the hours registration closes before the start. */
    public const string CLOSES_HOURS = 'registrationClosesHoursBefore';

    /**
     * @param  ?int  $cancelHoursBefore  The hours before the session starts until which a cancel gives back everything; null for the setting.
     * @param  ?int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid; null for the setting.
     * @param  ?int  $registrationClosesHoursBefore  The hours before the session starts at which registration closes; null for the setting.
     * @param  list<string>  $sent  The fields sent, for a change; every field for terms as they stand.
     */
    public function __construct(
        public ?int $cancelHoursBefore = null,
        public ?int $cancellationFeePercent = null,
        public ?int $registrationClosesHoursBefore = null,
        public array $sent = [self::CANCEL_HOURS, self::CANCELLATION_FEE, self::CLOSES_HOURS],
    ) {}

    /**
     * Terms from the fields sent, each by the API's name.
     *
     * @param  array<string, ?int>  $fields  Each field sent, a number or null.
     */
    public static function fromFields(array $fields): self
    {
        return new self($fields[self::CANCEL_HOURS] ?? null, $fields[self::CANCELLATION_FEE] ?? null, $fields[self::CLOSES_HOURS] ?? null, array_keys($fields));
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
