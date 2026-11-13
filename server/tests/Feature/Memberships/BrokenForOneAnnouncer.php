<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;

/**
 * A hook announcer that fails for one membership and hands every other hook on, so a test can show that
 * one membership whose changes cannot be announced does not stop the rest.
 */
final readonly class BrokenForOneAnnouncer implements HookAnnouncer
{
    /**
     * @param  HookAnnouncer  $next  Where every other hook goes.
     * @param  string  $brokenMembershipId  The public id of the membership it fails for.
     */
    public function __construct(
        private HookAnnouncer $next,
        private string $brokenMembershipId,
    ) {}

    /**
     * Fail for the broken membership, and hand any other hook on.
     *
     * @param  HookName  $hook  What happened.
     * @param  array<string, string|int|bool|null>  $about  What it is about.
     * @param  list<string>  $changedFields  The API's names of the fields that changed.
     *
     * @throws \RuntimeException For the broken membership.
     */
    #[\Override]
    public function announce(HookName $hook, array $about, array $changedFields = []): void
    {
        if (($about['membershipId'] ?? null) === $this->brokenMembershipId) {
            throw new \RuntimeException('This membership cannot be announced.');
        }
        $this->next->announce($hook, $about, $changedFields);
    }
}
