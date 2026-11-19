<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of a person to name them (docs/design.md SEC-10): their id and their name, both of the
 * visibility class `name`. It is always whole: an answer that carries it is given only to a caller who may
 * see the name, and the answer writer leaves out any other (R129).
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class PersonSummary implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The person's id (SSO-12).
     * @param  string  $name  Their display name.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $name,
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

    /**
     * The person named.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->id;
    }
}
