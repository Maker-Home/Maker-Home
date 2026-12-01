<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\RoleList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The roles the list of who has which role is filtered by (docs/design.md ADM-1, listRoles): the API's,
 * asked only of a person who may list roles, up to the largest page it gives.
 */
#[Scoped]
final class RoleChoices implements RecordChoices
{
    /** The most roles offered: the largest page the API gives. */
    private const int ROLES = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<RoleList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('listRoles')) {
            $this->asked = $this->pool->listRoles(limit: self::ROLES);
        }
    }

    /**
     * The roles, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not list roles, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $roles = $this->asked?->answer();
        if (! $roles instanceof RoleList) {
            return null;
        }
        $choices = [];
        foreach ($roles->items as $role) {
            $choices[$role->id] = $role->name;
        }

        return $choices;
    }
}
