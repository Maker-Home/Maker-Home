<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Contracts\Referable;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\PersonAuthorizationType;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\AuthorizedPerson;
use App\Support\Api\ResponseWriter;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A record mentioned inside another record's answer (docs/design.md API-4): its id and its name, one shape for
 * every type of record. The field that holds it says which type it mentions ({@see References}).
 *
 * A mention of a person is given as a person's name is given (SEC-10): to a caller who sees the person's name,
 * and otherwise left out, null, or the record that holds it is not given, as the field allows. A page that read
 * what its caller sees of all its people at once gives each mention those classes, so the writer asks nothing
 * more for each. A person on a session's roster is named by the roster's rule instead ({@see RosterAuthorization}), so an
 * answer kept for a repeat that holds one is served again only while the roster still gives the caller that person.
 *
 * A mention of a person is written as the contract's `personReference`: the answer writer adds the address of
 * the person's picture, `photoUrl`, read for the whole answer at once, where the caller is given the picture.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Name'])]
final readonly class Reference
{
    /**
     * @param  PublicId  $id  The record's id.
     * @param  string  $name  Its name.
     * @param  ?Person  $person  The person it mentions; null for a record of any other type, or a person known by id alone.
     * @param  bool  $ofPerson  Whether it mentions a person.
     * @param  ?list<VisibilityClass>  $seen  For a person, the classes the caller sees of them, read for a page at once; null where the writer asks.
     * @param  ?AuthorizedPerson  $reached  For a person on a session's roster, the roster's rule that names them; null for any other.
     */
    private function __construct(
        public PublicId $id,
        public string $name,
        private ?Person $person,
        private bool $ofPerson,
        private ?array $seen,
        private ?AuthorizedPerson $reached,
    ) {}

    /**
     * The reference to a record.
     *
     * @param  Referable  $record  The record.
     * @param  ?list<VisibilityClass>  $seen  For a person, the classes the caller sees of them, read for a page at once; null where the writer asks.
     */
    public static function of(Referable $record, ?array $seen = null): self
    {
        return new self($record->referenceId(), $record->referenceName(), $record instanceof Person ? $record : null, $record instanceof Person, $record instanceof Person ? $seen : null, null);
    }

    /**
     * The reference to a record of any type but a person, by its id and name as a page read them for many records
     * at once, with no record of its own: an area's, a program's or a certification's facts. A person is always
     * mentioned by their record ({@see self::of()}), so their name is given as a person's name is.
     *
     * @param  PublicId  $id  The record's id.
     * @param  string  $name  Its name.
     */
    public static function byId(PublicId $id, string $name): self
    {
        return new self($id, $name, null, false, null, null);
    }

    /**
     * The reference to a record, or null for none.
     *
     * @param  ?Referable  $record  The record; null for none.
     */
    public static function ofAny(?Referable $record): ?self
    {
        return $record === null ? null : self::of($record);
    }

    /**
     * The reference to a person on a class's roster, named by the roster's rule.
     *
     * @param  Person  $person  The person.
     * @param  Registration  $registration  Their registration, whose roster names them.
     */
    public static function onRoster(Person $person, Registration $registration): self
    {
        return new self($person->referenceId(), $person->referenceName(), $person, true, null, new AuthorizedPerson($person->publicId(), PersonAuthorizationType::Roster, $registration->publicId()->value));
    }

    /**
     * Whether it mentions a person, whose name is given as a person's name is.
     */
    public function ofPerson(): bool
    {
        return $this->ofPerson;
    }

    /**
     * The person it mentions, whose picture the answer gives beside the name ({@see ResponseWriter}); null for a
     * record of any other type.
     */
    public function person(): ?Person
    {
        return $this->person;
    }

    /**
     * For a person, the classes the caller sees of them, where a page read them; null where the writer asks.
     *
     * @return ?list<VisibilityClass>
     */
    public function visibleClasses(): ?array
    {
        return $this->seen;
    }

    /**
     * For a person on a class's roster, the roster's rule that names them; null for any other.
     */
    public function authorizedPerson(): ?AuthorizedPerson
    {
        return $this->reached;
    }
}
