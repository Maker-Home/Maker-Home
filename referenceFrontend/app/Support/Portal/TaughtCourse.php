<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * One row of "Courses you teach" on the page of classes (docs/design.md CERT-11, POR-12): a course whose
 * list of instructors the person is on, whether they are active for it, the address that marks them
 * active or not, and Edit the course, the page of its description and picture, with whether the course
 * answers that they are on its list of instructors, so they may use it.
 */
final readonly class TaughtCourse
{
    /**
     * @param  string  $name  The course's name.
     * @param  bool  $active  Whether the person is active for it.
     * @param  string  $change  The address Mark active and Mark not active send to.
     * @param  string  $edit  The address of Edit the course.
     * @param  bool  $editable  Whether the course answers that the person is on its list of instructors.
     * @param  string  $page  The address of the course's page, where its instructors read its reviews.
     */
    public function __construct(
        public string $name,
        public bool $active,
        public string $change,
        public string $edit,
        public bool $editable,
        public string $page,
    ) {}
}
