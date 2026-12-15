<?php

declare(strict_types=1);

namespace App\Support\Areas;

use App\Enums\Sessions\AgeLine;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Hardware\Hardware;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;

/**
 * What retiring an area moves to the area that takes it (docs/design.md ACC-29): the areas directly inside
 * it, its tools and the hardware located at it, each not retired; every coming session held in it, a session
 * that is not canceled and has not ended; every coming session, and every program not retired,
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
     * @param  list<Session>  $comingSessions  The coming sessions held in it.
     * @param  list<Session>  $sessionAccess  The coming sessions whose access opens it.
     * @param  list<Program>  $programAccess  The programs whose access opens it.
     * @param  list<Certification>  $certifications  The certifications that belong to it.
     * @param  ?list<array{fromAge: int, line: AgeLine}>  $ageLines  The lines the area that takes it is given, whole; null where nothing of its lines changes.
     * @param  list<Session>  $sessionUnlocks  Those of the coming sessions whose access opens it that keep its door unlocked, which moving turns off.
     * @param  list<Program>  $programUnlocks  Those of the programs whose access opens it that keep its door unlocked, which moving turns off.
     */
    public function __construct(
        public array $areas,
        public array $tools,
        public array $hardware,
        public array $comingSessions,
        public array $sessionAccess,
        public array $programAccess,
        public array $certifications,
        public ?array $ageLines,
        public array $sessionUnlocks,
        public array $programUnlocks,
    ) {}

    /**
     * Whether retiring it needs an area to take what moves: anything moves but its age lines, which alone
     * stay on the area retired.
     */
    public function needsMoveTo(): bool
    {
        return $this->areas !== [] || $this->tools !== [] || $this->hardware !== [] || $this->comingSessions !== []
            || $this->sessionAccess !== [] || $this->programAccess !== [] || $this->certifications !== [];
    }
}
