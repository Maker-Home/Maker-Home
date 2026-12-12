<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Models\Memberships\MembershipInvitation;
use App\Models\People\ContactPoint;
use App\Models\People\HouseholdMember;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Memberships\ConcurrentInvitationAnswer;
use Tests\Support\Memberships\ConcurrentPlanPersonAdd;

/**
 * Invitations accepted together (docs/design.md MEM-2, D271): each accept runs in a process of its own, released
 * together from a gate, so they truly meet on the membership's row and the invitation's. One invitation accepted
 * twice at once is accepted once, and the other press is answered as the first was; two invitations accepted at once
 * for the last place on a plan give it to one, and the other is refused as the plan being full; two invitations
 * of one new address to two plans accepted at once make one person, and the other is refused as being on a plan
 * already; two adds at once for the last place give it to one; and a child added with an address while that
 * address accepts an invitation to the plan take the same locks in the same order, so neither fails.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PlanPeopleRacesTest extends PlanPeopleTestCase
{
    public function test_one_invitation_accepted_twice_at_once_is_accepted_once(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $id = (string) $this->add($membership, $this->person(18, $this->address()), $as)->assertStatus(200)->json('invitations.0.id');
        $gate = 'test.gate:invitationTwice-'.bin2hex(random_bytes(4));
        $born = $this->people->bornYearsAgo(30)->format('Y-m-d');

        $responses = $this->runTogether($gate, [
            ConcurrentInvitationAnswer::command($id, $born, $gate),
            ConcurrentInvitationAnswer::command($id, $born, $gate),
        ]);

        sort($responses);
        $this->assertSame(['accepted', 'accepted'], $responses, 'The second press is answered as the first was.');
        $this->assertSame(1, $this->stored(HouseholdMember::class)->where('household_id', $this->membershipNow($membership)->household_id)->where('person_id', '<>', $membership->person_id)->whereNull('last_day')->count());
        DB::table('jobs')->where('payload', 'like', '%'.$id.'%')->delete();
    }

    public function test_two_invitations_accepted_at_once_for_the_last_place_give_it_to_one(): void
    {
        $family = $this->fixture->family();
        $membership = $family['membership'];
        [, $as] = $this->signedIn(person: $family['payer']);
        $first = (string) $this->add($membership, $this->person(18, $this->address()), $as)->assertStatus(200)->json('invitations.0.id');
        // A second invitation for the same last place, as an admin's change of the plan's size could leave one.
        $second = DB::transaction(function () use ($membership, $family, $first): MembershipInvitation {
            $made = new MembershipInvitation([
                'membership_id' => $membership->id, 'legal_name' => 'Sam Example', 'email' => $this->address(), 'age_band' => 18,
                'invited_by_person_id' => $family['payer']->id, 'expires_at' => $this->invitation($first)->expires_at,
                'accepted_at' => null, 'declined_at' => null, 'canceled_at' => null, 'person_id' => null,
            ]);
            $made->save();

            return $made;
        });
        $gate = 'test.gate:lastPlace-'.bin2hex(random_bytes(4));
        $born = $this->people->bornYearsAgo(30)->format('Y-m-d');

        $responses = $this->runTogether($gate, [
            ConcurrentInvitationAnswer::command($first, $born, $gate),
            ConcurrentInvitationAnswer::command($second->public_id, $born, $gate),
        ]);

        sort($responses);
        $this->assertSame(['accepted', 'householdFull'], $responses);
        $this->assertSame(4, $this->stored(HouseholdMember::class)->where('household_id', $family['household']->id)->whereNull('last_day')->count(), 'The plan covers four, and holds four.');
        DB::table('jobs')->where('payload', 'like', '%'.$first.'%')->orWhere('payload', 'like', '%'.$second->public_id.'%')->delete();
    }

    public function test_two_invitations_of_one_new_address_to_two_plans_accepted_at_once_make_one_person(): void
    {
        $email = $this->address();
        $invitations = [];
        for ($plans = 0; $plans < 2; $plans++) {
            [$membership, , $as] = $this->familyOfOne();
            $invitations[] = (string) $this->add($membership, $this->person(18, $email), $as)->assertStatus(200)->json('invitations.0.id');
        }
        $gate = 'test.gate:oneAddress-'.bin2hex(random_bytes(4));
        $born = $this->people->bornYearsAgo(30)->format('Y-m-d');

        $responses = $this->runTogether($gate, [
            ConcurrentInvitationAnswer::command($invitations[0], $born, $gate),
            ConcurrentInvitationAnswer::command($invitations[1], $born, $gate),
        ]);

        sort($responses);
        $this->assertSame(['accepted', 'householdConflict'], $responses, 'The second accept finds the person the first made, who is on a plan already.');
        $signsIn = $this->stored(ContactPoint::class)->where('for_sign_in', true)->whereRaw('lower(value) = lower(?)', [$email])->pluck('person_id')->all();
        $this->assertCount(1, $signsIn);
        $taken = array_values(array_filter(array_map(fn (string $id): ?int => $this->invitation($id)->person_id, $invitations)));
        $this->assertSame($signsIn, $taken, 'The one person who took a place signs in with the address.');
        foreach ($invitations as $id) {
            DB::table('jobs')->where('payload', 'like', '%'.$id.'%')->delete();
        }
    }

    public function test_two_adds_at_once_for_the_last_place_give_it_to_one(): void
    {
        [$membership, $payer] = $this->familyOfOne(2);
        $gate = 'test.gate:lastAdd-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentPlanPersonAdd::command($membership->public_id, $payer->public_id, $gate),
            ConcurrentPlanPersonAdd::command($membership->public_id, $payer->public_id, $gate),
        ]);

        sort($responses);
        $this->assertSame(['added', 'householdFull'], $responses);
        $this->assertSame(2, $this->stored(HouseholdMember::class)->where('household_id', $this->membershipNow($membership)->household_id)->whereNull('last_day')->count(), 'The plan covers two, and holds two.');
        DB::table('jobs')->where('payload', 'like', '%'.$membership->public_id.'%')->delete();
    }

    public function test_a_child_added_with_an_address_while_it_accepts_an_invitation_waits_its_turn(): void
    {
        [$membership, $payer, $as] = $this->familyOfOne();
        $email = $this->address();
        $invitation = (string) $this->add($membership, $this->person(18, $email), $as)->assertStatus(200)->json('invitations.0.id');
        $gate = 'test.gate:addAndAccept-'.bin2hex(random_bytes(4));
        $born = $this->people->bornYearsAgo(30)->format('Y-m-d');

        $responses = $this->runTogether($gate, [
            ConcurrentPlanPersonAdd::command($membership->public_id, $payer->public_id, $gate, $email),
            ConcurrentInvitationAnswer::command($invitation, $born, $gate),
        ]);

        // Both take the people, the membership and then the address, so one waits for the other and neither fails.
        $this->assertSame('added', $responses[0]);
        $this->assertContains($responses[1], ['accepted', 'householdConflict'], 'Accepted where it came first; where the child came first, the address is the child\'s, who is on a plan already.');
        $this->assertCount(1, $this->stored(ContactPoint::class)->where('for_sign_in', true)->whereRaw('lower(value) = lower(?)', [$email])->get());
        DB::table('jobs')->where('payload', 'like', '%'.$invitation.'%')->orWhere('payload', 'like', '%'.$membership->public_id.'%')->delete();
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> In the order of the commands.
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
