<?php

declare(strict_types=1);

namespace App\Http\Resources\TimeEntries;

use App\Models\People\Person;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The instructor a time entry is of (docs/design.md INS-1, EVT-11): their id and their name, and nothing
 * else of them. What it holds is decided by the class and not by the caller's relationship to the person,
 * as a class's page names its instructors to everyone who may read the class.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class TimeEntryInstructor
{
    /**
     * @param  PublicId  $id  The person's id.
     * @param  string  $name  Their display name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a person who teaches, or taught, the class.
     *
     * @param  Person  $person  The person.
     */
    public static function of(Person $person): self
    {
        return new self($person->publicId(), $person->display_name);
    }
}
