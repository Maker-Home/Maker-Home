<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;

/**
 * Where the visibility class of one sensitive field of a record is declared (AUD-7,
 * AUD-9, SEC-10): the property of the resource class that carries the field to a caller. The class is
 * declared there and nowhere else, so the trail reads it from there, and whoever may see the field on
 * that person today may read its before and after in the trail.
 *
 * Where the answer field carries the value only while the record is in one state (a contact point is the
 * sign-in address only while it is marked for signing in), the field names that yes-or-no column, and
 * its class is asked for only of an entry made while the record was in it.
 */
final readonly class PersonField
{
    /**
     * @param  class-string  $resource  The resource class that answers the field.
     * @param  string  $property  Its property that carries the field, with its `#[Visibility]`.
     * @param  ?string  $onlyWhere  A yes-or-no column of the record: the answer field carries the value only while that column is yes, read as it stood at the entry. Null for always.
     * @param  ?VisibilityClass  $readAs  The class its earlier values are read under in the trail, for a field an answer carries with its record and no class (a person's display name); null where the property declares one.
     */
    public function __construct(
        public string $resource,
        public string $property,
        public ?string $onlyWhere = null,
        public ?VisibilityClass $readAs = null,
    ) {}

    /**
     * The field's visibility class, as its resource class declares it, or the class it is read under in the
     * trail where it declares none.
     *
     * @throws \LogicException When the property does not exist or declares no visibility class.
     */
    public function visibilityClass(): VisibilityClass
    {
        try {
            $property = new \ReflectionProperty($this->resource, $this->property);
        } catch (\ReflectionException $missing) {
            throw new \LogicException("{$this->resource} has no property {$this->property}.", previous: $missing);
        }
        $attributes = $property->getAttributes(Visibility::class);
        if ($attributes === [] && $this->readAs !== null) {
            return $this->readAs;
        }
        if ($attributes === []) {
            throw new \LogicException("{$this->resource}::\${$this->property} declares no visibility class.");
        }

        return $attributes[0]->newInstance()->class;
    }
}
