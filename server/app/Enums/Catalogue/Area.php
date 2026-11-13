<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The areas permissions are grouped by (docs/design.md PRM-1): the catalogue `x-catalogues.areas`.
 */
enum Area: string
{
    case Members = 'members';
    case Money = 'money';
    case Events = 'events';
    case Certifications = 'certifications';
    case Access = 'access';
    case Messages = 'messages';
    case Reports = 'reports';
    case System = 'system';
}
