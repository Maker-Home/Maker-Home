<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\VisibilityClass;

/**
 * The visibility class of one field of a person, on the property of the resource class that carries
 * the field (docs/design.md SEC-10, API-1), and nowhere else. The answer writer leaves the field out of
 * an answer to a caller who may not see the class for that person.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Visibility
{
    /**
     * @param  VisibilityClass  $class  The field's class.
     */
    public function __construct(public VisibilityClass $class) {}
}
