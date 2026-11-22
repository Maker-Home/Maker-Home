<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Payment;
use App\Models\Registrations\Registration;
use App\Services\Ledger\Ledger;
use App\Services\Registrations\RegistrationReader;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\ConcurrentRegistrationCall;
use Tests\Support\TestClock;

/**
 * The same press of a registration's write sent twice at once from one tag, each with an idempotency key of its
 * own (docs/design.md API-26, EVT-7, EVT-21): each runs in a process of its own through the whole HTTP kernel,
 * released together from a gate, so they truly meet. The check of the tag holds the registration's row to the
 * commit, so one is taken and the other, checked once the first has written, finds the registration moved past
 * its tag and is refused with nothing written: one cancel gives the money back once and frees one seat, and one
 * excuse is written once with one audit entry. A press sent afterwards from the same tag is refused the same way.
 * An excuse of a no-show and a decline of its appeal sent at once take the registration's row, the person's and the
 * appeal's in one order, so both end, one after the other, each answered as it would be alone after the other.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RegistrationTagRacesTest extends NoShowAppealsTestCase
{
    public function test_two_cancels_from_one_tag_at_once_give_the_money_back_once_and_free_one_seat(): void
    {
        $event = $this->membersClass(seats: 2, price: 2500);
        $person = $this->member(null);
        [, $admin] = $this->signedIn([Permission::EventsRegistrationManage, Permission::MembersPersonView]);
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->sole();
        $lines = $this->app->make(RegistrationReader::class)->linesOf($registration);
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($person, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $lines, recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);
        [, $own] = $this->signedIn(person: $person);
        $tag = (string) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $own)->assertStatus(200)->json('yours.registration.etag');
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/cancellation';
        $live = static fn (): int => DB::table('event_registrations')->where('event_id', $event->id)->whereNull('canceled_at')->count();
        $seats = $live();

        $answers = $this->together(array_map(fn (int $press): array => ['method' => 'POST', 'path' => $path, 'body' => [], 'headers' => [...$own, 'If-Match' => $tag, 'Idempotency-Key' => 'cancel-'.$press.'-'.$this->unknownId()->value]], [1, 2]));

        $this->assertSame(['200', '412'], $this->statuses($answers));
        $this->assertSame([2500], array_map(intval(...), $this->stored(Credit::class)->where('payer_person_id', $person->id)->pluck('amount')->all()), 'The money is given back once.');
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $lines[0]->id)->count(), 'One void.');
        $this->assertSame($seats - 1, $live(), 'One seat is freed.');
        $stored = DB::table('event_registrations')->where('id', $registration->id)->first();
        $entries = DB::table('audit_entries')->count();
        $this->callOperation('POST', $path, [], [...$own, 'If-Match' => $tag, 'Idempotency-Key' => 'cancel-3-'.$this->unknownId()->value])->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertEquals($stored, DB::table('event_registrations')->where('id', $registration->id)->first(), 'A press afterwards from the same tag writes nothing.');
        $this->assertSame([$entries, 1], [DB::table('audit_entries')->count(), $this->stored(Credit::class)->where('payer_person_id', $person->id)->count()]);
    }

    public function test_two_excuses_from_one_tag_at_once_write_one_excuse_and_one_audit_entry(): void
    {
        [$person, $registration] = $this->missedOne();
        [, $as] = $this->signedIn([Permission::EventsRegistrationBlockDecide, Permission::EventsRegistrationBlockView, Permission::MembersPersonView]);
        $rows = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/noShows?limit=200', headers: $as)->assertStatus(200)->json('items'), static fn (mixed $row): bool => is_array($row) && ($row['registration']['id'] ?? null) === $registration->public_id));
        $this->assertCount(1, $rows);
        $tag = (string) $rows[0]['etag'];
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/noShowExcuse';
        $excuses = static fn (): int => DB::table('audit_entries')->where('record_public_id', $registration->public_id)->where('operation_id', 'excuseNoShow')->count();

        $answers = $this->together(array_map(static fn (string $reason): array => ['method' => 'PUT', 'path' => $path, 'body' => ['reason' => $reason], 'headers' => [...$as, 'If-Match' => $tag]], ['The class moved.', 'Was away that week.']));

        $this->assertSame(['200', '412'], $this->statuses($answers));
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->value('no_show_excused_at'));
        $this->assertSame(1, $excuses(), 'One excuse, one audit entry.');
        $this->callOperation('PUT', $path, ['reason' => 'A third time.'], [...$as, 'If-Match' => $tag])->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame(1, $excuses());
    }

    public function test_an_excuse_and_a_decline_of_its_appeal_at_once_end_one_after_the_other(): void
    {
        [$person, $registration] = $this->missedOne();
        $this->appeal($registration, $this->signedIn(person: $person)[1])->assertStatus(201);
        $appeal = $this->appealOf($registration);
        [, $as] = $this->signedIn([Permission::EventsRegistrationBlockDecide, Permission::EventsRegistrationBlockView, Permission::MembersPersonView]);
        $rows = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/noShows?limit=200', headers: $as)->assertStatus(200)->json('items'), static fn (mixed $row): bool => is_array($row) && ($row['registration']['id'] ?? null) === $registration->public_id));
        $this->assertCount(1, $rows);
        $appealTag = (string) $this->readAppeal($appeal, $as)->assertStatus(200)->json('etag');

        $answers = $this->together([
            ['method' => 'PUT', 'path' => '/api/v1/eventRegistrations/'.$registration->public_id.'/noShowExcuse', 'body' => ['reason' => 'Was in hospital that day.'], 'headers' => [...$as, 'If-Match' => (string) $rows[0]['etag']]],
            ['method' => 'POST', 'path' => '/api/v1/noShowAppeals/'.$appeal->public_id.'/decline', 'body' => ['reason' => 'Nothing on record backs it.'], 'headers' => [...$as, 'If-Match' => $appealTag, 'Idempotency-Key' => 'decline-'.$this->unknownId()->value]],
        ]);

        $declinedFirst = $this->appealOf($registration)->declined_at !== null;
        $this->assertSame(['200', $declinedFirst ? '200' : '409'], array_map(static fn (string $answer): string => explode(' ', $answer, 2)[0], $answers), 'Both end: declined first, the excuse follows; excused first, the decline finds the appeal granted.');
        $this->assertSame($declinedFirst ? null : 'appealClosed', json_decode(explode(' ', $answers[1], 2)[1], true)['error']['code'] ?? null);
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->value('no_show_excused_at'), 'The excuse is written either way.');
    }

    /**
     * Send several calls at once, each from a process of its own held at the gate until all are ready, and
     * give what each printed.
     *
     * @param  list<array{method: string, path: string, body: ?array<string, string>, headers: array<string, string>}>  $calls  The calls.
     * @return list<string> In the order of the calls.
     */
    private function together(array $calls): array
    {
        $gate = 'test.gate:registrationTag-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($calls as $call) {
            $command = ConcurrentRegistrationCall::command([...$call, 'currency' => self::CURRENCY, 'waiver' => $this->waiver->public_id, 'folders' => $this->folders->root, 'queue' => $this->queue, 'gate' => $gate]);
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto($command)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }

    /**
     * The statuses the calls were answered with, the lowest first.
     *
     * @param  list<string>  $answers  What each process printed.
     * @return list<string>
     */
    private function statuses(array $answers): array
    {
        $statuses = array_map(static fn (string $answer): string => explode(' ', $answer, 2)[0], $answers);
        sort($statuses);

        return $statuses;
    }
}
