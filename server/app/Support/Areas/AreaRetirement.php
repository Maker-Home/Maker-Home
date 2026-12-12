<?php

declare(strict_types=1);

namespace App\Support\Areas;

use App\Enums\EventGround\AgeLine;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;

/**
 * What retiring an area moves to the area that takes it (docs/design.md ACC-29): the areas directly inside
 * it, its tools and the hardware located at it, each not retired; every coming event held in it, an event
 * that is not canceled and has a meeting not yet ended; every coming event, and every course not retired,
 * whose access opens it, with those that keep its door unlocked, which moving turns off; every
 * certification not retired that belongs to it; and its age lines that the area
 * that takes it is to take, sent whole as setting an area's lines takes them. Each list is in the order of
 * the row keys. It is read, and writes nothing.
 */
final readonly class AreaRetirement
{
    /**
     * @param  list<Area>  $areas  The areas directly inside it.
     * @param  list<Tool>  $tools  Its tools.
     * @param  list<Hardware>  $hardware  The hardware located at it.
     * @param  list<Event>  $comingEvents  The coming events held in it.
     * @param  list<Event>  $eventAccess  The coming events whose access opens it.
     * @param  list<Course>  $courseAccess  The courses whose access opens it.
     * @param  list<Certification>  $certifications  The certifications that belong to it.
     * @param  ?list<array{fromAge: int, line: AgeLine}>  $ageLines  The lines the area that takes it is given, whole; null where nothing of its lines changes.
     * @param  list<Event>  $eventUnlocks  Those of the coming events whose access opens it that keep its door unlocked, which moving turns off.
     * @param  list<Course>  $courseUnlocks  Those of the courses whose access opens it that keep its door unlocked, which moving turns off.
     */
    public function __construct(
        public array $areas,
        public array $tools,
        public array $hardware,
        public array $comingEvents,
        public array $eventAccess,
        public array $courseAccess,
        public array $certifications,
        public ?array $ageLines,
        public array $eventUnlocks,
        public array $courseUnlocks,
    ) {}

    /**
     * Whether retiring it needs an area to take what moves: anything moves but its age lines, which alone
     * stay on the area retired.
     */
    public function needsMoveTo(): bool
    {
        return $this->areas !== [] || $this->tools !== [] || $this->hardware !== [] || $this->comingEvents !== []
            || $this->eventAccess !== [] || $this->courseAccess !== [] || $this->certifications !== [];
    }
}
