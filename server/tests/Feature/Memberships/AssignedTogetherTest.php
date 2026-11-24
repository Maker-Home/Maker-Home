<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Memberships\ConcurrentAssignment;

/**
 * Assignments sent at once (docs/design.md API-4, MEM-11, R64, R228). One assignMembership sent twice
 * with one idempotency key and one body: each runs in a process of its own, released together from a gate, so the two truly meet on
 * the real advisory lock of the key and the real commit. One membership is assigned and announced once;
 * both are answered the same 201, or the second, still waiting on the first, is answered
 * `idempotencyKeyInFlight`. Two to be paid for one person under two keys, and two in one household, give
 * one membership and one invoice, and the other is refused `alreadyMember`.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AssignedTogetherTest extends MembershipsTestCase
{
    public function test_two_assignments_with_one_key_sent_together_assign_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd]);
        $holder = $this->people->person();
        $body = ['personId' => $holder->public_id, 'planId' => $this->fixture->plan()->public_id, 'withoutCharge' => true, 'reason' => 'Helps every week.'];
        $headers = [...$as, 'Idempotency-Key' => 'together-'.$this->unknownId()->value];

        $answers = $this->sendTogether([[$body, $headers], [$body, $headers]]);

        $assigned = $this->stored(Membership::class)->where('person_id', $holder->id)->pluck('public_id')->all();
        $this->assertCount(1, $assigned, 'The person holds one membership.');
        $announced = DB::table('hook_outbox')->where('name', HookName::MembershipStarted->value)->where('ids', 'like', '%'.$assigned[0].'%')->count();
        $this->assertSame(1, $announced, 'It is announced once.');
        $statuses = array_map(static fn (array $answer): int => $answer[0], $answers);
        sort($statuses);
        $this->assertSame(201, $statuses[0]);
        foreach ($answers as [$status, $answer]) {
            if ($status === 201) {
                $this->assertSame($assigned[0], $answer['id'] ?? null, 'Each 201 names the one membership.');
            } else {
                $this->assertSame(409, $status);
                $this->assertSame('idempotencyKeyInFlight', $answer['error']['code'] ?? null);
            }
        }
    }

    public function test_two_assignments_to_be_paid_for_one_person_under_two_keys_assign_once_and_invoice_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $holder = $this->people->person();
        $body = ['personId' => $holder->public_id, 'planId' => $this->fixture->plan()->public_id, 'withoutCharge' => false];

        $answers = $this->sendTogether([[$body, [...$as, 'Idempotency-Key' => 'first-'.$this->unknownId()->value]], [$body, [...$as, 'Idempotency-Key' => 'second-'.$this->unknownId()->value]]]);

        $this->assertSame(1, $this->stored(Membership::class)->where('person_id', $holder->id)->count(), 'The person holds one membership.');
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $holder->id)->count(), 'One first term is invoiced.');
        $this->assertSame([201, 409], self::statuses($answers));
        $this->assertSame(['alreadyMember'], self::codes($answers));
    }

    public function test_two_assignments_at_once_in_one_household_give_one_membership_and_one_refusal(): void
    {
        [, $as] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $plan = $this->fixture->plan(4)->public_id;
        $call = fn (Person $person, bool $free): array => [
            ['personId' => $person->public_id, 'planId' => $plan, 'withoutCharge' => $free, ...($free ? ['reason' => 'Sponsored family.'] : [])],
            [...$as, 'Idempotency-Key' => 'household-'.$this->unknownId()->value],
        ];

        foreach ([false, true] as $free) {
            ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->people->household();
            $answers = $this->sendTogether([$call($payer, $free), $call($adult, $free)]);

            $this->assertSame(1, $this->stored(Membership::class)->where('household_id', $household->id)->count(), 'The household holds one membership.');
            $this->assertSame($free ? 0 : 1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count(), 'One first term is invoiced where one is paid for.');
            $this->assertSame([201, 409], self::statuses($answers));
            $this->assertSame(['alreadyMember'], self::codes($answers));
        }
    }

    /**
     * The statuses of some answers, lowest first.
     *
     * @param  list<array{0: int, 1: array<string, mixed>}>  $answers  The answers.
     * @return list<int>
     */
    private static function statuses(array $answers): array
    {
        $statuses = array_map(static fn (array $answer): int => $answer[0], $answers);
        sort($statuses);

        return $statuses;
    }

    /**
     * The refusal codes of some answers that were refused.
     *
     * @param  list<array{0: int, 1: array<string, mixed>}>  $answers  The answers.
     * @return list<mixed>
     */
    private static function codes(array $answers): array
    {
        return array_values(array_map(static fn (array $answer): mixed => $answer[1]['error']['code'] ?? null, array_filter($answers, static fn (array $answer): bool => $answer[0] !== 201)));
    }

    /**
     * Send some calls from processes of their own at once, released from one gate, and give each answer.
     *
     * @param  list<array{0: array<string, string|bool>, 1: array<string, string>}>  $calls  Each call's body and headers, the token and the key among them.
     * @return list<array{0: int, 1: array<string, mixed>}> Each answer's status and body, in the order of the calls.
     */
    private function sendTogether(array $calls): array
    {
        $gate = 'test.gate:assign-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($calls as $sender => [$body, $headers]) {
            // The organization charges in the plans' currency, as this test's own settings say.
            $call = ['body' => $body, 'headers' => $headers, 'address' => '2001:db8:17:ff::'.dechex($sender + 1), 'gate' => $gate, 'settings' => [SystemSettings::ORGANIZATION_CURRENCY => 'USD']];
            $process = proc_open([PHP_BINARY, '-r', ConcurrentAssignment::command($call)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$printed} {$errors}");
            [$status, $json] = explode(' ', $printed, 2) + [1 => ''];
            $decoded = json_decode($json, true);
            $answers[] = [(int) $status, is_array($decoded) ? $decoded : []];
        }

        return $answers;
    }
}
