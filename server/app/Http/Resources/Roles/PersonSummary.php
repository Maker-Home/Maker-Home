<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Contracts\PersonRecordSight;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of a person to name them (docs/design.md SEC-10): their id and their name, both of the
 * visibility class `name`. It is always whole: an answer that carries it is given only to a caller who may
 * see the name, and the answer writer leaves out any other (R129). A page that read what its caller sees of
 * all its people at once gives each summary those classes, so the writer asks nothing more for each.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class PersonSummary implements PersonRecordSight
{
    /**
     * @param  PublicId  $id  The person's id (SSO-12).
     * @param  string  $name  Their display name.
     * @param  ?list<VisibilityClass>  $seen  The classes the caller sees of the person, read for a page at once; null where the writer asks.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $name,
        private ?array $seen = null,
    ) {}

    /**
     * The answer for a person.
     *
     * @param  Person  $person  The person.
     * @param  ?list<VisibilityClass>  $seen  The classes the caller sees of them, read for a page at once; null where the writer asks.
     */
    public static function of(Person $person, ?array $seen = null): self
    {
        return new self($person->publicId(), $person->display_name, $seen);
    }

    /**
     * The classes the caller sees of the person, where the page read them.
     *
     * @return ?list<VisibilityClass>
     */
    #[\Override]
    public function classesSeen(): ?array
    {
        return $this->seen;
    }

    /**
     * None: a summary carries no field given beyond its class.
     *
     * @return list<string>
     */
    #[\Override]
    public function seenBeyondClass(): array
    {
        return [];
    }

    /**
     * The person named.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->id;
    }
}
