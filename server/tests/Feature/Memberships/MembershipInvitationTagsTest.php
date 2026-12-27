<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Http\Middleware\RequireIfMatch;
use App\Models\Memberships\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The writes of an invitation to take a place on a plan take the invitation's tag, which its two reads give alike
 * (API-26, MEM-2).
 */
final class MembershipInvitationTagsTest extends PlanPeopleTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_the_payer_cancels_an_invitation_only_from_its_current_tag_as_the_membership_reads_it(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $email = $this->address();
        $id = $this->invite($membership, $as, $email);
        $read = '/api/v1/memberships/'.$membership->public_id.'/invitations';

        $this->assertRefusal([428, 'ifMatchNeeded'], $this->callOperation('DELETE', $this->invitationPath($id), null, $as));
        $stale = $this->withTagFoundIn($read, $id, $as);
        $this->assertArrayHasKey(RequireIfMatch::HEADER, $stale, 'The payer is given the invitation among the plan\'s.');
        $this->sendAgain($membership, $as, $email);
        $stored = $this->storedRow($id);
        $entries = $this->auditEntries();

        $this->assertRefusal([412, 'changedSinceRead'], $this->callOperation('DELETE', $this->invitationPath($id), null, $stale));
        $this->assertSame([$stored, $entries], [$this->storedRow($id), $this->auditEntries()], 'Nothing is written.');

        $this->callOperation('DELETE', $this->invitationPath($id), null, $this->withTagFoundIn($read, $id, $as))->assertStatus(204);
        $this->assertNotNull($this->invitation($id)->canceled_at);
    }

    public function test_the_person_invited_answers_only_from_the_current_tag_of_the_links_read_which_is_the_tag_the_payer_is_given(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $email = $this->address();
        $id = $this->invite($membership, $as, $email);
        $link = $this->linkToken($id);
        $path = $this->invitationPath($id).'/decline';
        // The link reads the invitation alone and the payer as a row of the plan's list, so the two tags are marked as a
        // read's and a row's (RecordTag::READ, RecordTag::ROW), and name one version.
        $own = (string) ($this->withTagOf($this->invitationPath($id), $link)[RequireIfMatch::HEADER] ?? '');
        $listed = (string) ($this->withTagFoundIn('/api/v1/memberships/'.$membership->public_id.'/invitations', $id, $as)[RequireIfMatch::HEADER] ?? '');
        $this->assertSame([1, 1], [preg_match('/^"r[0-9a-f]{32}"$/', $own), preg_match('/^"l[0-9a-f]{32}"$/', $listed)]);
        $this->assertSame(substr($own, 2), substr($listed, 2), 'Both reads give the invitation one version.');

        $this->assertRefusal([428, 'ifMatchNeeded'], $this->callOperation('POST', $path, null, $link));
        $stale = $this->withTagOf($this->invitationPath($id), $link);
        $this->sendAgain($membership, $as, $email);
        $stored = $this->storedRow($id);
        $entries = $this->auditEntries();

        $this->assertRefusal([412, 'changedSinceRead'], $this->callOperation('POST', $path, null, $stale));
        $this->assertSame([$stored, $entries], [$this->storedRow($id), $this->auditEntries()], 'Nothing is written.');

        $answered = $this->callOperation('POST', $path, null, $this->withTagOf($this->invitationPath($id), $link))->assertStatus(200)->assertJsonPath('state', 'declined');
        $this->assertSame($answered->headers->get('ETag'), $answered->json('etag'), 'It answers the invitation with its new tag.');
        $this->assertNotSame($stale[RequireIfMatch::HEADER] ?? null, $answered->json('etag'));
    }

    /**
     * Invite an adult to a plan, as its payer.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $as  Its payer.
     * @param  string  $email  The address invited.
     * @return string The invitation's id.
     */
    private function invite(Membership $membership, array $as, string $email): string
    {
        $this->add($membership, $this->person(18, $email), $as)->assertStatus(200);
        foreach ($this->invitationsOf($membership->public_id, $as) as $invitation) {
            if ($invitation['email'] === $email) {
                return (string) $invitation['id'];
            }
        }
        $this->fail('The invitation is not in the plan\'s list of invitations.');
    }

    /**
     * The payer sends the invitation of an address again a minute later, which gives it a new time to run out.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $as  Its payer.
     * @param  string  $email  The address.
     */
    private function sendAgain(Membership $membership, array $as, string $email): void
    {
        $this->travel(1)->minutes();
        $this->add($membership, $this->person(18, $email), $as)->assertStatus(200);
    }

    /**
     * What is stored of an invitation.
     *
     * @param  string  $id  Its id.
     * @return array<string, mixed>
     */
    private function storedRow(string $id): array
    {
        return (array) DB::table('membership_invitations')->where('public_id', $id)->first();
    }

    /**
     * Hold an answer to a refusal's status and code.
     *
     * @param  array{0: int, 1: string}  $expected  The status and the code.
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function assertRefusal(array $expected, TestResponse $response): void
    {
        $this->assertSame($expected, [$response->getStatusCode(), $response->json('error.code')]);
    }
}
