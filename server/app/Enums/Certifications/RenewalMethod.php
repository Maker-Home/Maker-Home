<?php

declare(strict_types=1);

namespace App\Enums\Certifications;

/**
 * A way a certification may be renewed, giving it another validity period without earning it again
 * (docs/design.md CERT-7, D53).
 */
enum RenewalMethod: string
{
    /** By completing its refresher course, usually shorter than the course that grants it. */
    case RefresherCourse = 'refresherCourse';

    /** By completing the course that grants it again. */
    case Course = 'course';

    /** By a new grant from a person allowed to grant it by hand. */
    case Grant = 'grant';
}
