<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Models\Memberships\Membership;

/**
 * A plan's invitations as its list gives them, the oldest first, for a test of a membership's people (MEM-2): they are
 * no field of the membership, but an include of its read and a list of their own.
 */
trait ReadsInvitations
{
    /**
     * Add a person to a plan through the operation, and the id of the plan's first invitation then, the oldest.
     *
     * @param  array<string, mixed>  $body  The person.
     * @param  array<string, string>  $headers  The caller.
     */
    protected function added(Membership $membership, array $body, array $headers): string
    {
        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/addPerson', $body, $headers)->assertStatus(200);

        return (string) ($this->invitationsOf($membership->public_id, $headers)[0]['id'] ?? '');
    }

    /**
     * Every invitation of a membership's plan, as listMembershipInvitations gives them to a caller, one page of the most.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  array<string, string>  $headers  The caller.
     * @return list<array<string, mixed>>
     */
    protected function invitationsOf(string $membershipId, array $headers): array
    {
        $page = $this->callOperation('GET', '/api/v1/memberships/'.$membershipId.'/invitations?limit=200', headers: $headers)->assertStatus(200);
        $this->assertNull($page->json('nextCursor'), 'One page holds them.');

        /** @var list<array<string, mixed>> */
        return (array) $page->json('items');
    }
}
