<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Models\People\Person;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A person who teaches an event, as its page names them (docs/design.md EVT-11): their id and their name,
 * and nothing else of them. What it holds is decided by the event and not by the caller's relationship to
 * the person: a class's page names its instructors to everyone who may read the event whole, so a person
 * signing up sees who teaches it.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class CalendarInstructor
{
    /**
     * @param  PublicId  $id  The person's id.
     * @param  string  $name  Their name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a person who teaches.
     *
     * @param  Person  $person  The person.
     */
    public static function of(Person $person): self
    {
        return new self($person->publicId(), $person->name);
    }
}
