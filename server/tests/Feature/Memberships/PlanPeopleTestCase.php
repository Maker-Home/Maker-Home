<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\People\PersonRecords;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Memberships\SendPlanPeopleNotice;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\Person;
use App\Services\People\PersonRecordService;
use App\Support\Refusal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of a plan's other people (docs/design.md MEM-2, D271, D273): a family membership in good
 * standing, the paths of its operations, the link of an invitation exchanged for its token, and the jobs its
 * operations push, read back from the queue.
 */
abstract class PlanPeopleTestCase extends MembershipsTestCase
{
    /** What an admin who adds people for a payer holds, with the classes that read the answer whole. */
    protected const array ADMIN = [Permission::MembersMembershipInvitationDelete, Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonDelete, Permission::MembersMembershipPersonSendSetUpLink, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([PersonRecords::class, PersonRecordService::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
    }

    /**
     * A family membership of one payer, in good standing, on a plan of some people, covering no household yet,
     * as joining online leaves it.
     *
     * @param  int  $covers  How many people its plan covers.
     * @return array{0: Membership, 1: Person, 2: array<string, string>} The membership, its payer and the payer's headers.
     */
    protected function familyOfOne(int $covers = 4): array
    {
        $membership = $this->fixture->inGoodStanding($this->fixture->plan($covers), $this->people->withSignIn());
        $payer = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        [, $as] = $this->signedIn(person: $payer);

        return [$membership, $payer, $as];
    }

    /**
     * Add a person to a plan.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, mixed>  $body  The input.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function add(Membership $membership, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', $this->peoplePath($membership), $body, $as);
    }

    /**
     * The input of a person, a child unless an age band is named.
     *
     * @param  int  $ageBand  The band.
     * @param  ?string  $email  The address; none when null.
     * @return array<string, mixed>
     */
    protected function person(int $ageBand = 0, ?string $email = null): array
    {
        $body = ['legalName' => 'Robin Example', 'ageBand' => $ageBand];

        return $email === null ? $body : [...$body, 'email' => $email];
    }

    /**
     * The path of a membership's people.
     *
     * @param  Membership  $membership  The membership.
     */
    protected function peoplePath(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/people';
    }

    /**
     * The path of an invitation.
     *
     * @param  string  $invitationId  The invitation's public id.
     */
    protected function invitationPath(string $invitationId): string
    {
        return '/api/v1/membershipInvitations/'.$invitationId;
    }

    /**
     * Cancel an invitation through the operation, as the payer or an admin does it from the membership's
     * read, which gives them its invitations: with the tag the invitation carries there (docs/design.md
     * API-26), where the caller is given it.
     *
     * @param  string  $invitationId  The invitation's id.
     * @param  array<string, string>  $headers  Who cancels it.
     * @return TestResponse<Response>
     */
    protected function cancelInvitation(string $invitationId, array $headers): TestResponse
    {
        $membership = $this->stored(Membership::class)->whereKey($this->stored(MembershipInvitation::class)->where('public_id', $invitationId)->value('membership_id'))->first();
        $tagged = $membership === null ? $headers : $this->withTagFoundIn('/api/v1/memberships/'.$membership->public_id, $invitationId, $headers);

        return $this->callOperation('DELETE', $this->invitationPath($invitationId), null, $tagged);
    }

    /**
     * A new address of this test's own.
     */
    protected function address(): string
    {
        return 'invited-'.strtolower($this->ids->next()->value).'@example.org';
    }

    /**
     * The headers of an invitation's link's token, exchanged through the operation.
     *
     * @param  string  $invitationId  The invitation's public id.
     * @return array<string, string>
     */
    protected function linkToken(string $invitationId): array
    {
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::MembershipInvitation, $invitationId);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }
        $response = $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * An invitation as stored.
     *
     * @param  string  $invitationId  Its public id.
     */
    protected function invitation(string $invitationId): MembershipInvitation
    {
        return $this->stored(MembershipInvitation::class)->where('public_id', $invitationId)->sole();
    }

    /**
     * The notices of a plan's people on the queue, as key and record, in the order pushed.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function noticesQueued(): array
    {
        $found = [];
        foreach ($this->queued(SendPlanPeopleNotice::class) as $job) {
            $found[] = [$job->notice, $job->recordId];
        }

        return $found;
    }

    /**
     * The people whose set-up link is on the queue, by public id, in the order pushed.
     *
     * @return list<string>
     */
    protected function setUpLinksQueued(): array
    {
        return array_map(static fn (SendSetUpLink $job): string => $job->personId, $this->queued(SendSetUpLink::class));
    }

    /**
     * The jobs of one class on the queue, in the order pushed.
     *
     * @template TJob of object
     *
     * @param  class-string<TJob>  $class  The job's class.
     * @return list<TJob>
     */
    protected function queued(string $class): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $made = is_string($command) ? unserialize($command, ['allowed_classes' => [$class]]) : null;
            if ($made instanceof $class) {
                $jobs[] = $made;
            }
        }

        return $jobs;
    }

    /**
     * The statements a call ran that write, counted by what they do and the table they write, sorted.
     *
     * @param  \Closure(): mixed  $call  The call.
     * @return array<string, int>
     */
    protected function writesOf(\Closure $call): array
    {
        $seen = [];
        DB::listen(static function (QueryExecuted $query) use (&$seen): void {
            $seen[] = $query->sql;
        });
        $call();
        $ran = $seen;
        $writes = [];
        foreach ($ran as $sql) {
            if (preg_match('/^\s*(insert into|update|delete from)\s+"?([a-z_]+)"?/i', $sql, $found) === 1) {
                $key = strtolower($found[1]).' '.$found[2];
                $writes[$key] = ($writes[$key] ?? 0) + 1;
            }
        }
        ksort($writes);

        return $writes;
    }

    /**
     * An answer's body with every id, name and moment it holds put as one placeholder, so two answers about
     * different records compare by everything else.
     *
     * @param  array<array-key, mixed>  $body  The body, decoded.
     * @return array<array-key, mixed>
     */
    protected static function shapeOf(array $body): array
    {
        $shape = [];
        foreach ($body as $key => $value) {
            $shape[$key] = match (true) {
                is_array($value) => self::shapeOf($value),
                is_string($key) && is_string($value) && preg_match('/(^id$|Id$|^name$|At$)/', $key) === 1 => '*',
                default => $value,
            };
        }

        return $shape;
    }

    /**
     * A membership as stored now.
     *
     * @param  Membership  $membership  The membership.
     */
    protected function membershipNow(Membership $membership): Membership
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->firstOrFail();
    }
}
