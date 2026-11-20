<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;

/**
 * The input of setting what a certification carries (docs/design.md PRM-3, PRM-5, PRM-7): its level in every
 * area, the permissions apart and where they reach, sent whole.
 */
#[NamedInput('levels', 'roleLevelsInput')]
#[Describes('The level the certification carries in each of the eight areas, as a role does: each includes the ones below it.', field: 'levels')]
#[Describes('The permissions that stand apart from the levels that the certification carries by name. A permission that sits at a level is refused here: the certification holds it by its level. The global admin permission is refused with globalAdminOnCertification: give it with a role.', field: 'permissionsApart', checkedBeyondRules: true)]
#[Describes('Where the permissions reach: everywhere; area, the area the certification is managed from and every area inside it; or course, each course whose instructor certification it is. Within a limit, only the permissions that may be limited to it are given. area on a certification managed from no area, and course on one no course names for its instructors, are refused with limitNotAllowed.', field: 'within')]
#[Example(['levels' => ['members' => 'view', 'money' => 'none', 'events' => 'edit', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'], 'permissionsApart' => [], 'within' => 'course'])]
final class SetCertificationPermissionsRequest extends ApiRequest
{
    use ReadsCertificationPermissions;
}
