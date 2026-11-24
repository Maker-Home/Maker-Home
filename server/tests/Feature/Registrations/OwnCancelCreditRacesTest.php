<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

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
use Tests\Support\Registrations\ConcurrentRegistrationCancel;
use Tests\Support\TestClock;

/**
 * A person's own cancel of a seat paid in cash, sent twice at once (docs/design.md EVT-7, PAY-16): each
 * runs in a process of its own, released together from a gate, so they truly meet. The registration's row
 * lets one cancel it and give its money back as credit, and the other waits, finds it canceled and is
 * answered as it stands: one credit, one void.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class OwnCancelCreditRacesTest extends RegistrationsTestCase
{
    public function test_two_cancels_of_one_registration_at_once_give_one_credit(): void
    {
        $event = $this->membersClass(seats: 2, price: 2500);
        $person = $this->member(null);
        [, $admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->sole();
        $lines = $this->app->make(RegistrationReader::class)->linesOf($registration);
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($person, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $lines, recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);
        $gate = 'test.gate:ownCancelCredit-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentRegistrationCancel::command($registration->public_id, $person->public_id, self::CURRENCY, $this->folders->root, $gate, $this->queue),
            ConcurrentRegistrationCancel::command($registration->public_id, $person->public_id, self::CURRENCY, $this->folders->root, $gate, $this->queue),
        ]);

        $this->assertSame(['canceled', 'canceled'], $answers);
        $this->assertSame([2500], array_map(intval(...), $this->stored(Credit::class)->where('payer_person_id', $person->id)->pluck('amount')->all()), 'One credit.');
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $lines[0]->id)->count(), 'One void.');
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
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
}
