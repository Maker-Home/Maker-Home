<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\Recovery\MethodRequest;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Tests\Support\LegacySubscriptions\ConcurrentSubscriptionReports;

/**
 * Reports of one subscription a payment company runs itself, sent together (docs/design.md INT-16,
 * PAY-55, PAY-56): each runs in a process of its own, released together from a gate, so they truly meet.
 * The same report taken twice at once is kept once and records one payment; two payments of one
 * subscription reported at once link it once and are each recorded, one after the other, each paying a
 * term of its own. The end of a subscription reported beside a payment of it is taken one after the other:
 * the payment is recorded once, the subscription ends once, and its payer is asked once to save a method.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class LegacySubscriptionRacesTest extends LegacySubscriptionsTestCase
{
    public function test_the_same_report_taken_twice_at_once_is_kept_once_and_records_one_payment(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $at = (string) $this->app->make(ClockInterface::class)->now()->getTimestamp();
        $values = [$this->plugin->id->value, 'I-SUB-RACE-SAME', 'PAY-RACE-SAME', '2500', $email, $at];

        $answers = $this->runTogether([$values, $values]);

        $this->assertSame(['taken', 'taken'], $answers);
        $this->assertSame(1, $this->stored(LegacySubscriptionReport::class)->where('subscription_reference', 'I-SUB-RACE-SAME')->count());
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-RACE-SAME'))->count());
        $this->assertCount(1, $this->renewals($person));
    }

    public function test_two_payments_of_one_subscription_reported_at_once_link_it_once_and_each_pays_a_term(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $before = (string) $this->paidThrough($membership);
        $at = (string) $this->app->make(ClockInterface::class)->now()->getTimestamp();

        $answers = $this->runTogether([
            [$this->plugin->id->value, 'I-SUB-RACE-TWO', 'PAY-RACE-ONE', '2500', $email, $at],
            [$this->plugin->id->value, 'I-SUB-RACE-TWO', 'PAY-RACE-TWO', '2500', $email, $at],
        ]);

        $this->assertSame(['taken', 'taken'], $answers);
        $this->assertSame(1, $this->stored(LegacySubscription::class)->where('company_reference', 'I-SUB-RACE-TWO')->count(), 'The subscription is linked once.');
        $this->assertSame(2, $this->stored(Payment::class)->whereIn('reference', [LegacySubscriptionPayments::reference($this->plugin, 'PAY-RACE-ONE'), LegacySubscriptionPayments::reference($this->plugin, 'PAY-RACE-TWO')])->count());
        $renewals = $this->renewals($person);
        $this->assertCount(2, $renewals, 'Each pays a term of its own.');
        $this->assertGreaterThan($before, (string) $this->paidThrough($membership));
        $this->assertSame(0, DB::table('legacy_subscriptions')->where('membership_id', $membership->id)->where('company_reference', '!=', 'I-SUB-RACE-TWO')->count());
    }

    public function test_the_end_of_a_subscription_reported_beside_a_payment_ends_it_once_and_records_the_payment_once(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $now = $this->app->make(ClockInterface::class)->now();
        $this->send($this->paymentReport('I-SUB-RACE-END', 'PAY-RACE-END-1', 2500, $email, $now->modify('-1 day')));
        $requests = $this->stored(MethodRequest::class)->where('person_id', $person->id)->count();

        $answers = $this->runTogether([
            [$this->plugin->id->value, 'I-SUB-RACE-END', 'PAY-RACE-END-2', '2500', $email, (string) $now->modify('-1 hour')->getTimestamp()],
            [$this->plugin->id->value, 'I-SUB-RACE-END', '', '0', $email, (string) $now->getTimestamp(), SubscriptionReportType::Ended->value],
        ]);

        $this->assertSame(['taken', 'taken'], $answers);
        $subscription = $this->subscription('I-SUB-RACE-END');
        $this->assertSame([LegacySubscriptionStatus::Ended, $now->getTimestamp()], [$subscription->status(), $subscription->ended_at?->getTimestamp()]);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-RACE-END-2'))->count(), 'The payment is recorded once, whichever came first.');
        $this->assertSame($requests + 1, $this->stored(MethodRequest::class)->where('person_id', $person->id)->count(), 'The payer is asked once to save a method.');
    }

    /**
     * Hand reports over from several processes at once, and give what each printed.
     *
     * @param  list<list<string>>  $reports  What each process is given.
     * @return list<string>
     */
    private function runTogether(array $reports): array
    {
        $gate = 'test.gate:legacySubscriptions-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($reports as $values) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentSubscriptionReports::command($values, self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
