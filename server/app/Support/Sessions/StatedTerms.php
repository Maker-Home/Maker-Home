<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * Terms for registering and canceling as they are stated (EVT-1, EVT-7): the seconds of the
 * full refund, the cancellation fee after them and the seconds before the start at which registration closes, each a
 * number or null for the organization's setting. A program states those its classes start with, and a
 * change states those sent, each with whether it was sent.
 */
final readonly class StatedTerms
{
    /** The field of the seconds of the full refund, as the API names it. */
    public const string CANCEL_SECONDS = 'cancelSecondsBefore';

    /** The field of the cancellation fee after them. */
    public const string CANCELLATION_FEE = 'cancellationFeePercent';

    /** The field of the seconds registration closes before the start. */
    public const string CLOSES_SECONDS = 'registrationClosesSecondsBefore';

    /**
     * @param  ?int  $cancelSecondsBefore  The seconds before the session starts until which a cancel gives back everything; null for the setting.
     * @param  ?int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid; null for the setting.
     * @param  ?int  $registrationClosesSecondsBefore  The seconds before the session starts at which registration closes; null for the setting.
     * @param  list<string>  $sent  The fields sent, for a change; every field for terms as they stand.
     */
    public function __construct(
        public ?int $cancelSecondsBefore = null,
        public ?int $cancellationFeePercent = null,
        public ?int $registrationClosesSecondsBefore = null,
        public array $sent = [self::CANCEL_SECONDS, self::CANCELLATION_FEE, self::CLOSES_SECONDS],
    ) {}

    /**
     * Terms from the fields sent, each by the API's name.
     *
     * @param  array<string, ?int>  $fields  Each field sent, a number or null.
     */
    public static function fromFields(array $fields): self
    {
        return new self($fields[self::CANCEL_SECONDS] ?? null, $fields[self::CANCELLATION_FEE] ?? null, $fields[self::CLOSES_SECONDS] ?? null, array_keys($fields));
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
