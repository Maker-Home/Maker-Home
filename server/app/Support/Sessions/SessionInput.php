<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\WaitlistMode;

/**
 * What a caller sent of a session's own facts (docs/design.md EVT-1, EVT-5, EVT-12, EVT-28, EVT-29), to
 * make one or to change one: each fact with whether it was sent at all, since a fact left out is filled
 * from a previous session where one is made, and left as it is where one is changed. A session's name,
 * text, who can come, seats and pricing levels are its program's and are never sent. A null that was sent
 * means none: no note, the setting's terms.
 */
final readonly class SessionInput
{
    /** The facts that can be sent, by the API's names. */
    public const array FIELDS = ['programId', 'private', 'note', 'registration', 'cancelHoursBefore', 'cancellationFeePercent', 'registrationClosesHoursBefore', 'guestLimit', 'waitlistMode'];

    /**
     * @param  list<string>  $sent  The facts sent, each one of {@see FIELDS}.
     * @param  ?string  $programId  The public id of the program it is a session of.
     * @param  ?SessionRegistration  $registration  How a person comes.
     * @param  ?int  $cancelHoursBefore  The hours before it starts until which a cancel gives back everything; null, sent, for the setting.
     * @param  ?int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid; null, sent, for the setting.
     * @param  ?int  $registrationClosesHoursBefore  The hours before it starts at which registration closes; null, sent, for the setting.
     * @param  ?bool  $private  Whether it is a private use of an area.
     * @param  ?string  $note  A word for this one session; null, sent, for none.
     * @param  ?int  $guestLimit  How many guests one registration may bring, 0 to 8.
     * @param  ?WaitlistMode  $waitlistMode  How its waiting list works; null, sent, for the organization's default.
     *
     * @throws \InvalidArgumentException When a fact named as sent is not one of {@see FIELDS}.
     */
    public function __construct(
        public array $sent,
        public ?string $programId = null,
        public ?SessionRegistration $registration = null,
        public ?int $cancelHoursBefore = null,
        public ?int $cancellationFeePercent = null,
        public ?int $registrationClosesHoursBefore = null,
        public ?bool $private = null,
        public ?string $note = null,
        public ?int $guestLimit = null,
        public ?WaitlistMode $waitlistMode = null,
    ) {
        if (array_diff($sent, self::FIELDS) !== []) {
            throw new \InvalidArgumentException('Only the facts of a session are sent.');
        }
    }

    /**
     * Whether no fact was sent at all, as for a change of what a session's registrations open alone.
     */
    public function hasNoDetail(): bool
    {
        return $this->sent === [];
    }

    /**
     * Whether a fact was sent.
     *
     * @param  string  $field  One of {@see FIELDS}.
     */
    public function has(string $field): bool
    {
        return in_array($field, $this->sent, true);
    }
}
