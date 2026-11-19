<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * One row of "Courses you teach" on the Teaching page (docs/design.md CERT-11, POR-12): a course whose
 * list of instructors the person is on, whether they are active for it, and the address that marks them
 * active or not.
 */
final readonly class TaughtCourse
{
    /**
     * @param  string  $name  The course's name.
     * @param  bool  $active  Whether the person is active for it.
     * @param  string  $change  The address Mark active and Mark not active send to.
     */
    public function __construct(
        public string $name,
        public bool $active,
        public string $change,
    ) {}
}
