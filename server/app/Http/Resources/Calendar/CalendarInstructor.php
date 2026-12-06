<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Contract\StringFormat;
use App\Models\People\Person;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A person who teaches an event, as its page names them (docs/design.md EVT-11, MEM-13): their id, their
 * name and the address of the photo they gave, which is read by its own operation, and nothing else of them. What it
 * holds is decided by the event and not by the caller's relationship to the person: a class's page names
 * its instructors to everyone who may read the event whole, so a person signing up sees who teaches it.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person', 'photoUrl' => 'https://server.example.org/api/v1/events/Ev7mZx2NvR9tLb4WpY8sHd/instructors/Kq7mZx2NvR9tLb4WpY8sHd/photo?v=3f9a1c2b7d4e5f60'])]
final readonly class CalendarInstructor
{
    /**
     * @param  PublicId  $id  The person's id.
     * @param  string  $name  Their display name.
     * @param  ?string  $photoUrl  The address of the photo the event's page shows of them: readEventInstructorPhoto for the event and the person on this server, whose query changes when the photo does, so a changed photo is a new address. Null where they gave none.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Format(StringFormat::Uri)] public ?string $photoUrl,
    ) {}

    /**
     * The answer for a person who teaches.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $photoUrl  The address of their photo; null for none.
     */
    public static function of(Person $person, ?string $photoUrl): self
    {
        return new self($person->publicId(), $person->display_name, $photoUrl);
    }
}
