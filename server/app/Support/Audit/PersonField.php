<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;

/**
 * Where the visibility class of one sensitive field of a record is declared (docs/design.md AUD-7,
 * AUD-9, SEC-10): the property of the resource class that carries the field to a caller. The class is
 * declared there and nowhere else, so the trail reads it from there, and whoever may see the field on
 * that person today may read its before and after in the trail.
 */
final readonly class PersonField
{
    /**
     * @param  class-string  $resource  The resource class that answers the field.
     * @param  string  $property  Its property that carries the field, with its `#[Visibility]`.
     */
    public function __construct(
        public string $resource,
        public string $property,
    ) {}

    /**
     * The field's visibility class, as its resource class declares it.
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
        if ($attributes === []) {
            throw new \LogicException("{$this->resource}::\${$this->property} declares no visibility class.");
        }

        return $attributes[0]->newInstance()->class;
    }
}
