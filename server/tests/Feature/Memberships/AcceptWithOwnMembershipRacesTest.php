<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\PlanTerm;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\People\PersonRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Memberships\ConcurrentOwnMembershipAccept;

/**
 * A person who pays for a membership of their own accepting a place on another payer's plan, sent together with
 * what could take the same money (docs/design.md MEM-2, PAY-16, PAY-41): each runs in a process of its own,
 * released together from a gate, so they truly meet. Two presses of Accept at once end the membership once
 * and give one refund, and the other is answered as the first was. An accept and the renewal of the membership on
 * its billing day take turns on the person's rows and ledger lock: either the accept ends it first and
 * nothing renews, or the renewal charges first and the accept is refused while that payment goes through. An
 * accept and an admin's move up now of the same membership take turns the same way: either the accept ends it
 * first and the change is refused, or the change orders its charge first and the accept is refused while that
 * payment goes through.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AcceptWithOwnMembershipRacesTest extends BillingTestCase
{
    use OwnMembershipToEnd;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([PersonRepository::class, PersonRecordService::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
    }

    public function test_two_accepts_at_once_end_the_membership_once_with_one_refund(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        $refund = (string) $this->read($invited)->json('ownMembership.refundAmount.amount');
        $values = [$invited['id'], (string) $own['person']->date_of_birth, $refund];

        $responses = $this->runTogether([['accept', $values], ['accept', [...$values]]]);

        sort($responses);
        $this->assertSame(['accepted', 'accepted'], $responses, 'The second press is answered as the first was.');
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->count(), 'One refund.');
        $this->assertSame(1, $this->stored(Credit::class)->where('given_back_of_line_id', $own['line']->id)->count(), 'One void gave the unused part back once.');
        $this->assertNotNull($this->app->make(HouseholdRepository::class)->findMember($own['person']));
        DB::table('jobs')->where('payload', 'like', '%'.$invited['id'].'%')->delete();
    }

    public function test_an_accept_and_the_renewal_on_the_billing_day_take_turns(): void
    {
        $own = $this->ownTerm();
        $renewalDay = MembershipTermDays::after($own['last'], 1);
        $this->onDay($renewalDay);
        $invited = $this->invited($own['person']);
        $this->read($invited)->assertJsonPath('ownMembership.refundAmount.amount', 0);
        $charges = $this->stored(Charge::class)->where('person_id', $own['person']->id)->count();

        [$accept, $bill] = $this->runTogether([
            ['accept', [$invited['id'], (string) $own['person']->date_of_birth, '0']],
            ['bill', [$own['person']->public_id, $renewalDay]],
        ]);

        $endsOn = $this->stored(Membership::class)->whereKey($own['membership']->id)->value('ends_on');
        $renewals = $this->stored(Invoice::class)->where('payer_person_id', $own['person']->id)->where('origin_key', 'like', 'renewal:%')->count();
        if ($accept === 'accepted') {
            $this->assertSame([RefusalCode::NothingOwed->value, MembershipTermDays::before($renewalDay), 0, $charges], [$bill, $endsOn, $renewals, $this->stored(Charge::class)->where('person_id', $own['person']->id)->count()], 'The accept ended it first, so nothing renews.');
        } else {
            $this->assertSame([RefusalCode::PaymentUnderWay->value, 'charged', null, 1], [$accept, $bill, $endsOn, $renewals], 'The renewal charged first, so the accept waits for that payment.');
        }
        DB::table('jobs')->where('payload', 'like', '%'.$invited['id'].'%')->orWhere('payload', 'like', '%'.$own['person']->public_id.'%')->delete();
    }

    public function test_an_accept_and_a_move_up_now_of_the_same_membership_take_turns(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        $refund = (string) $this->read($invited)->json('ownMembership.refundAmount.amount');
        $up = $this->planOf(PlanTerm::Monthly, 4000);
        $charges = $this->stored(Charge::class)->where('person_id', $own['person']->id)->count();

        [$accept, $change] = $this->runTogether([
            ['accept', [$invited['id'], (string) $own['person']->date_of_birth, $refund]],
            ['moveUpNow', [$own['membership']->public_id, $this->people->person()->public_id, $up->public_id]],
        ]);

        $newest = $this->stored(Charge::class)->where('person_id', $own['person']->id)->orderByDesc('id')->value('public_id');
        if ($accept === 'accepted') {
            $this->assertSame($charges, $this->stored(Charge::class)->where('person_id', $own['person']->id)->count(), "The accept ended it first, so the change is refused: {$change}.");
            $this->assertNotSame($newest, $change);
        } else {
            $this->assertSame([RefusalCode::PaymentUnderWay->value, $newest], [$accept, $change], 'The change ordered its charge first, so the accept waits for that payment.');
        }
        DB::table('jobs')->where('payload', 'like', '%'.$invited['id'].'%')->orWhere('payload', 'like', '%'.$own['person']->public_id.'%')->delete();
    }

    /**
     * Run pieces of work from several processes at once, at the test's moment, and give what each printed.
     *
     * @param  list<array{0: string, 1: list<string>}>  $work  Each piece and what it is given.
     * @return list<string> In the order of the pieces.
     */
    private function runTogether(array $work): array
    {
        $gate = 'test.gate:ownMembershipAccept-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $moment = CarbonImmutable::now()->format(\DATE_ATOM);
        $started = [];
        foreach ($work as [$piece, $values]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentOwnMembershipAccept::command($piece, $values, self::CURRENCY, $this->folders->root, $moment, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
