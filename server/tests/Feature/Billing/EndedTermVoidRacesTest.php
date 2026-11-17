<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\Billing\ConcurrentEndedTermVoid;

/**
 * A payment of an ended term and the job that voids ended terms, sent together (docs/design.md PAY-29,
 * R645): each runs in a process of its own, released together from a gate, so they truly meet. The job
 * decides under the locks of the line's payers, which the payment takes too, so they leave either a paid
 * term or a voided unpaid one, and never a paid line voided.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class EndedTermVoidRacesTest extends CheckoutsTestCase
{
    public function test_a_payment_and_the_job_at_once_leave_a_paid_term_or_a_voided_unpaid_one_never_a_paid_line_voided(): void
    {
        $outcomes = [];
        foreach (range(1, 4) as $round) {
            $lapsed = $this->fixture->lapsed();
            $payer = $this->stored(Person::class)->whereKey($lapsed->payer_person_id)->sole();
            $invoice = $this->termInvoice($payer, $lapsed);
            $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();

            [, $paid] = $this->runTogether([['voidEnded', []], ['pay', [$invoice->public_id, '2500']]]);

            $this->assertSame('paid', $paid, "The payment is recorded, round {$round}.");
            $figures = $this->app->make(LedgerReader::class)->figures([$line->id])[$line->id];
            $voids = $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', LedgerAdjustmentType::Void->value)->count();
            $allocated = (int) $this->stored(PaymentAllocation::class)->where('invoice_line_id', $line->id)->sum('amount');
            if ($voids === 0) {
                $this->assertTrue($figures->paidInFull, "The payment came first: the term is paid, round {$round}.");
                $outcomes['paid'] = true;
            } else {
                $this->assertTrue($figures->void, "The job came first: the term is void, round {$round}.");
                $this->assertSame(0, $allocated, "A voided term was never paid, round {$round}.");
                $outcomes['voided'] = true;
            }
        }
        $this->assertNotSame([], $outcomes);
    }

    /**
     * An unpaid term of a lapsed membership, ended a month ago.
     *
     * @param  Person  $payer  Who pays.
     * @param  Membership  $membership  The membership.
     */
    private function termInvoice(Person $payer, Membership $membership): Invoice
    {
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', new Money(2500, self::CURRENCY), new LineTerm($this->ledgerRows->day(-29), $this->ledgerRows->day(0)))),
        ], $this->ledgerRows->day(-29)));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    /**
     * Run pieces of work from several processes at once, at the test's moment, and give what each printed.
     *
     * @param  list<array{0: string, 1: list<string>}>  $work  Each piece and what it is given.
     * @return list<string> In the order of the pieces.
     */
    private function runTogether(array $work): array
    {
        $gate = 'test.gate:endedTermVoid-'.bin2hex(random_bytes(4));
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
            $process = proc_open([PHP_BINARY, '-r', ConcurrentEndedTermVoid::command($piece, $values, self::CURRENCY, $moment, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
