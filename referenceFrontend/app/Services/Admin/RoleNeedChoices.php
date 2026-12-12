<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\NeededCertification;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Roles\RoleNeeds;
use App\Support\Admin\Roles\UnreadableResponse;
use App\Support\Api\ShownRefusal;

/**
 * The certifications a role's form offers as what the role needs (docs/design.md PRM-7): one read of
 * `listCertifications`, the largest page, kept to those in use, or its refusal as the form draws it in
 * place of the ticks.
 */
final readonly class RoleNeedChoices
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as the form draws it.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The choices, each certification's name by its id, or the refusal of the read.
     *
     * @param  list<NeededCertification>  $needed  What the role needs now; empty for a new role.
     * @return array<string, string>|ShownRefusal
     */
    public function read(array $needed = []): array|ShownRefusal
    {
        try {
            $certifications = $this->pool->listCertifications(limit: RoleNeeds::READ)->answer();
        } catch (UnexpectedAnswer $failure) {
            $certifications = UnreadableResponse::of($failure);
        }

        return $certifications instanceof Refusal
            ? $this->refusals->forPerson($certifications, 'listCertifications')
            : RoleNeeds::choices($certifications, $needed);
    }
}
