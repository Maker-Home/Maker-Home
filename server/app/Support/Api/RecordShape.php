<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\ShapedPathRecordResource;
use Closure;

/**
 * One shape a record is given to clients in (docs/design.md API-26): its read, its row of a list, or the row of
 * another list that gives it in a class of its own, built only when the check of a write's `If-Match` asks for
 * it ({@see ShapedPathRecordResource}, {@see IfMatchCheck}). A summary of a record is never a shape.
 */
final readonly class RecordShape
{
    /**
     * @param  class-string  $class  The resource class the shape is built as.
     * @param  bool  $row  Whether its tag is marked as a row's, as an item of a page of a list ({@see Page}) is;
     *                     false for a read, and for an item of a list of its own class, which is written as a
     *                     read is.
     * @param  Closure(): ?object  $build  Builds it for the caller, under the locks already taken; null where the
     *                                     caller is not given it.
     */
    public function __construct(
        public string $class,
        public bool $row,
        private Closure $build,
    ) {}

    /**
     * The shape as the caller is given it now.
     *
     * @return ?object The resource, of {@see self::$class}; null where the caller is not given it.
     *
     * @throws \LogicException When what is built is not of the shape's class.
     */
    public function build(): ?object
    {
        $built = ($this->build)();
        if ($built !== null && ! $built instanceof $this->class) {
            throw new \LogicException('A shape of '.$this->class.' was built as '.$built::class.'.');
        }

        return $built;
    }
}
