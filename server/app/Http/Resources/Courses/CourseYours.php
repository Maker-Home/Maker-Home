<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Http\Resources\ClassRequests\ClassRequest;

/**
 * What a course is to the caller's own person (docs/design.md EVT-17, POR-8): their open request for it,
 * whether asking for it would be taken now and, where not, what keeps them from it, worked out by the one
 * decision asking itself is taken by, so a screen never offers what asking then refuses.
 */
final readonly class CourseYours
{
    /**
     * @param  ?ClassRequest  $classRequest  Their open request for the course, as the operations of class requests give one; null for none.
     * @param  bool  $mayRequest  Whether asking for the course for themselves now would be taken.
     * @param  ?CourseMissing  $missing  What keeps them from asking now; null where they may.
     */
    public function __construct(
        public ?ClassRequest $classRequest,
        public bool $mayRequest,
        public ?CourseMissing $missing,
    ) {}
}
