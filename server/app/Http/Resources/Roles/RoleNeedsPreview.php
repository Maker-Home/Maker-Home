<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Contract\Derived;
use App\Support\Contract\References;

/**
 * Who would stop were a role to need some certifications (docs/design.md PRM-7): each holder whose holding
 * of the role counts now and would stop counting at once, for the screen's "{n} holders would stop now:
 * {names}" before Save. Each holder is a reference, given as every reference to a person is (SEC-10), as in
 * the list of given roles. None for a role that carries the global admin permission, which keeps working.
 */
final readonly class RoleNeedsPreview
{
    /**
     * @param  list<Reference>  $stopping  The holders who would stop, in the order they were recorded.
     */
    public function __construct(
        #[Derived] #[References('person')] public array $stopping,
    ) {}

    /**
     * The preview, of the holders the caller may see.
     *
     * @param  list<Person>  $stopping  Every holder who would stop.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of a person.
     */
    public static function of(array $stopping, \Closure $mentionGiven): self
    {
        return new self(array_values(array_map(Reference::of(...), array_filter($stopping, $mentionGiven))));
    }
}
