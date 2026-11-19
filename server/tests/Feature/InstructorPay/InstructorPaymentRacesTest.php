<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\InstructorPay\InstructorPaymentVoid;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\InstructorPay\ConcurrentInstructorPayment;

/**
 * Payments to an instructor sent together (docs/design.md INS-6): each in a process of its own, released
 * together from a gate. Of two payments at once of the same lines, the lock of the lines' rows lets one
 * record them and the other find them paid, refused as not payable, and never a server error. Of two voids
 * at once of one payment, the lock of its row lets one void it and the other find it voided. Of a payment of
 * a line beside a void of the payment it is on, whichever runs first, the line stands on one payment at
 * most, and a new payment names the line of the voided one.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class InstructorPaymentRacesTest extends InstructorPaymentsTestCase
{
    /** How many times two payments are run together. */
    private const int ROUNDS = 4;

    public function test_two_payments_at_once_of_the_same_lines_record_one(): void
    {
        $teacher = $this->people->withSignIn();
        [$treasurer] = $this->treasurer();
        for ($round = 0; $round < self::ROUNDS; $round++) {
            [, $first] = $this->taughtLine($teacher, 1000);
            [, $second] = $this->taughtLine($teacher, 2000);
            $ids = [$second->public_id, $first->public_id];
            $gate = 'test.gate:instructorPayment-'.bin2hex(random_bytes(4));

            $answers = $this->runTogether($gate, [
                ConcurrentInstructorPayment::command($teacher->public_id, $ids, $treasurer->public_id, $gate),
                ConcurrentInstructorPayment::command($teacher->public_id, array_reverse($ids), $treasurer->public_id, $gate),
            ]);

            sort($answers);
            $this->assertSame(['earningNotPayable', 'recorded'], $answers);
            $this->assertSame(1, $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $first->id)->count(), 'Paid once.');
            $this->assertSame(1, $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $second->id)->count(), 'Paid once.');
        }
    }

    public function test_two_voids_at_once_of_one_payment_void_it_once(): void
    {
        $teacher = $this->people->withSignIn();
        [$treasurer, $as] = $this->treasurer();
        for ($round = 0; $round < self::ROUNDS; $round++) {
            [, $line] = $this->taughtLine($teacher, 1000);
            $paymentId = (string) $this->record($teacher, [$line], $as)->assertStatus(201)->json('id');
            $gate = 'test.gate:instructorPaymentVoid-'.bin2hex(random_bytes(4));

            $answers = $this->runTogether($gate, [
                ConcurrentInstructorPayment::voiding($paymentId, $treasurer->public_id, $gate),
                ConcurrentInstructorPayment::voiding($paymentId, $treasurer->public_id, $gate),
            ]);

            sort($answers);
            $this->assertSame(['paymentVoided', 'voided'], $answers);
            $payment = $this->stored(InstructorPayment::class)->where('public_id', $paymentId)->sole();
            $this->assertSame(1, $this->stored(InstructorPaymentVoid::class)->where('instructor_payment_id', $payment->id)->count(), 'Voided once.');
        }
    }

    public function test_a_payment_beside_a_void_of_the_payment_its_line_is_on_leaves_the_line_on_one_payment_that_stands(): void
    {
        $teacher = $this->people->withSignIn();
        [$treasurer, $as] = $this->treasurer();
        for ($round = 0; $round < self::ROUNDS; $round++) {
            [, $line] = $this->taughtLine($teacher, 1000);
            $paymentId = (string) $this->record($teacher, [$line], $as)->assertStatus(201)->json('id');
            $gate = 'test.gate:instructorPaymentBeside-'.bin2hex(random_bytes(4));

            [$void, $record] = $this->runTogether($gate, [
                ConcurrentInstructorPayment::voiding($paymentId, $treasurer->public_id, $gate),
                ConcurrentInstructorPayment::command($teacher->public_id, [$line->public_id], $treasurer->public_id, $gate),
            ]);

            $this->assertSame('voided', $void);
            $this->assertContains($record, ['recorded', 'earningNotPayable'], 'Paid anew after the void, or refused before it; never an error.');
            $chain = array_values($this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->orderBy('id')->get()->all());
            $this->assertCount($record === 'recorded' ? 2 : 1, $chain);
            if ($record === 'recorded') {
                $this->assertSame($chain[0]->id, $chain[1]->previous_line_id, 'The new payment names the line of the voided one.');
            }
            $standing = $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->whereNotIn('instructor_payment_id', $this->stored(InstructorPaymentVoid::class)->select('instructor_payment_id'))->count();
            $this->assertSame($record === 'recorded' ? 1 : 0, $standing, 'The line stands on one payment at most.');
        }
    }

    /**
     * Start processes that wait at a gate, open it, and read what each printed.
     *
     * @param  string  $gate  The session lock the processes wait at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> What each printed, in the order started.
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
