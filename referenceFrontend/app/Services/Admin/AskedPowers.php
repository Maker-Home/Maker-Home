<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Certification;
use App\ApiClient\CertificationHolding;
use App\ApiClient\GivenRole;
use App\ApiClient\PendingCall;
use App\ApiClient\RoleList;

/**
 * The reads of the card "What they can do" that {@see PersonPowers::ask()} added to the request's pool,
 * with the sources they are of, from which {@see PersonPowers::drawn()} draws the lines.
 */
final readonly class AskedPowers
{
    /**
     * @param  list<GivenRole>  $roles  The roles the person holds now, as their record carries them.
     * @param  list<CertificationHolding>  $holdings  The holdings that count now and carry permissions.
     * @param  ?PendingCall<RoleList>  $roleList  The read of the roles; null where the person holds none.
     * @param  array<string, PendingCall<Certification>>  $certifications  The read of each holding's certification, by the holding's id.
     */
    public function __construct(
        public array $roles,
        public array $holdings,
        public ?PendingCall $roleList,
        public array $certifications,
    ) {}
}
