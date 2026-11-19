<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Models\People\Person;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The instructor a line of earnings is for (docs/design.md INS-4): their id and their name, and nothing
 * else of them.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class EarningInstructor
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
     * The answer for a person.
     *
     * @param  Person  $person  The person.
     */
    public static function of(Person $person): self
    {
        return new self($person->publicId(), $person->display_name);
    }
}
