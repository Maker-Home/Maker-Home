<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * One class a person teaches, as their list of classes and the card on their home draw it
 * (docs/design.md POR-12): its title, the way to its roster, when its next meeting is (or its last,
 * where all are over), where, how many are registered and checked in, where the server says, and the
 * mark of a request to move or cancel it that waits for an admin (EVT-11), and the line that says it
 * closed to its instructors with its attendance not submitted, whose roster is then not offered.
 */
final readonly class TaughtClass
{
    /**
     * @param  string  $eventId  The class's id.
     * @param  string  $title  Its title.
     * @param  string  $href  Its roster's address.
     * @param  string  $when  When the meeting shown starts, in words.
     * @param  ?string  $where  Where it is; null where the server says nowhere.
     * @param  ?string  $counts  "8 registered, 5 checked in", with "and 4 guests" after each for a class whose registrations bring guests; null where the server gives no count.
     * @param  bool  $today  Whether a meeting of it is on today.
     * @param  ?string  $requested  "Move requested" or "Cancel requested"; null where no request waits.
     * @param  ?string  $closed  "This class closed 3 days after it ended. Ask an admin to submit its attendance."; null where it is open to them.
     * @param  bool  $practice  Whether it is the practice class (docs/design.md EVT-48), by its id.
     */
    public function __construct(
        public string $eventId,
        public string $title,
        public string $href,
        public string $when,
        public ?string $where,
        public ?string $counts,
        public bool $today,
        public ?string $requested = null,
        public ?string $closed = null,
        public bool $practice = false,
    ) {}

    /**
     * When and where, as one line says it.
     */
    public function whenAndWhere(): string
    {
        return $this->where === null || $this->where === '' ? $this->when : $this->when.' · '.$this->where;
    }
}
