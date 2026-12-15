<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of asking what setting a certification's permissions would do (docs/design.md PRM-3, PRM-7),
 * before it is saved: the same set as a save sends.
 */
#[Describes('The permissions the certification holds, the whole list. A permission that is built in, which only a relationship or good standing gives, is refused. The global admin permission is refused with globalAdminOnCertification: give it with a role.', field: 'permissions', checkedBeyondRules: true)]
#[Describes('Where the permissions reach: everywhere; area, the area the certification belongs to and every area inside it; or program, each program whose instructor certification it is. Within a limit, only the permissions that may be limited to it are given. area on a certification of no area, and program on one no program names for its instructors, are refused with limitNotAllowed.', field: 'within')]
#[Example(['permissions' => ['members.identityCheck.create', 'members.identityCheck.view'], 'within' => 'program'])]
final class PreviewCertificationPermissionsRequest extends ApiRequest
{
    use ReadsCertificationPermissions;
}
