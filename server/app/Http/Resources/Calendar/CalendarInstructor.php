<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Models\People\Person;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A person who teaches an event, as its page names them (docs/design.md EVT-11, MEM-13): their id, their
 * name and whether they gave a photo, which is read by its own operation, and nothing else of them. What it
 * holds is decided by the event and not by the caller's relationship to the person: a class's page names
 * its instructors to everyone who may read the event whole, so a person signing up sees who teaches it.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person', 'hasPhoto' => true])]
final readonly class CalendarInstructor
{
    /**
     * @param  PublicId  $id  The person's id.
     * @param  string  $name  Their display name.
     * @param  bool  $hasPhoto  Whether they gave a photo, the one the event's page shows of them.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public bool $hasPhoto,
    ) {}

    /**
     * The answer for a person who teaches.
     *
     * @param  Person  $person  The person.
     * @param  bool  $hasPhoto  Whether they gave a photo.
     */
    public static function of(Person $person, bool $hasPhoto): self
    {
        return new self($person->publicId(), $person->display_name, $hasPhoto);
    }
}
