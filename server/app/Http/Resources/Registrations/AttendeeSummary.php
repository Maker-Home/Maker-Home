<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Models\People\Person;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A person on a class's roster (docs/design.md EVT-9, EVT-11): their id and their name, and nothing else
 * of them. What it holds is decided by the roster, not by the caller's relationship to the person: an
 * instructor of the class is given each person registered by name, to take its attendance, and an admin
 * only those whose names they may see (R129).
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class AttendeeSummary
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
     * The answer for a person registered.
     *
     * @param  Person  $person  The person.
     */
    public static function of(Person $person): self
    {
        return new self($person->publicId(), $person->name);
    }
}
