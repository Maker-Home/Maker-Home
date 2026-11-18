<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * One class a person teaches, as their list of classes and the card on their home draw it
 * (docs/design.md POR-12): its title, the way to its roster, when its next meeting is (or its last,
 * where all are over), where, and how many are registered and checked in, where the server says.
 */
final readonly class TaughtClass
{
    /**
     * @param  string  $eventId  The class's id.
     * @param  string  $title  Its title.
     * @param  string  $href  Its roster's address.
     * @param  string  $when  When the meeting shown starts, in words.
     * @param  ?string  $where  Where it is; null where the server says nowhere.
     * @param  ?string  $counts  "8 registered, 5 checked in"; null where the server gives no count.
     * @param  bool  $today  Whether a meeting of it is on today.
     */
    public function __construct(
        public string $eventId,
        public string $title,
        public string $href,
        public string $when,
        public ?string $where,
        public ?string $counts,
        public bool $today,
    ) {}

    /**
     * When and where, as one line says it.
     */
    public function whenAndWhere(): string
    {
        return $this->where === null || $this->where === '' ? $this->when : $this->when.' · '.$this->where;
    }
}
