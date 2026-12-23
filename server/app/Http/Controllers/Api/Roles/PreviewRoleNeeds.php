<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\PreviewRoleNeedsRequest;
use App\Http\Resources\Roles\RoleNeedsPreview;
use App\Models\Permissions\Role as RoleRecord;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\RoleNeeds;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Ask who would stop were a role to need some certifications (PRM-7): each holder whose holding of the
 * role counts now and would stop counting at once. Nothing is written, and a certification is refused as
 * the save would refuse it.
 */
final readonly class PreviewRoleNeeds
{
    /**
     * @param  RoleNeeds  $needs  What a role needs, and who would stop.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private RoleNeeds $needs,
        private PersonMentions $mentions,
    ) {}

    /**
     * The preview.
     *
     * @param  PreviewRoleNeedsRequest  $request  What it would need.
     * @param  RoleRecord  $roleId  The role the path named.
     * @return RoleNeedsPreview|Refusal A refusal with code `unknownReference` naming the field of a
     *                                  certification deleted or never made.
     */
    public function __invoke(PreviewRoleNeedsRequest $request, RoleRecord $roleId): RoleNeedsPreview|Refusal
    {
        $needs = $this->needs->inUse($request->needsCertifications(), false);
        if ($needs instanceof Refusal) {
            return $needs;
        }

        return RoleNeedsPreview::of($this->needs->wouldStop($roleId, $needs), $this->mentions->givenTo(Caller::of($request)));
    }
}
