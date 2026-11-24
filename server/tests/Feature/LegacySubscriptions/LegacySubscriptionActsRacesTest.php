<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Enums\SignIn\SignInFactor;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\People\Person;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\LegacySubscriptions\ConcurrentLegacySubscriptionActs;

/**
 * An admin's acts on a legacy subscription sent beside others (docs/design.md PAY-55, PAY-56, INT-16): each
 * runs in a process of its own, released together from a gate, so they truly meet. One held payment
 * assigned twice at once is assigned once and recorded once, and the other is refused; an admin's end of a
 * subscription beside the payment company's own report of it ends it once.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class LegacySubscriptionActsRacesTest extends LegacySubscriptionsTestCase
{
    public function test_one_held_payment_assigned_twice_at_once_is_assigned_and_recorded_once(): void
    {
        ['membership' => $membership] = $this->member();
        $this->send($this->paymentReport('I-SUB-RACE-ASSIGN', 'PAY-RACE-ASSIGN', 2500, 'nobody-'.$this->ids->next()->value.'@example.org'));
        $held = $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-RACE-ASSIGN')->sole();
        [$first, $firstSession] = $this->admin([Permission::MoneyHeldPaymentAssign, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [$second, $secondSession] = $this->admin([Permission::MoneyHeldPaymentAssign, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);

        $answers = $this->runTogether([
            ['assign', $held->public_id, $membership->public_id, $first->public_id, $firstSession],
            ['assign', $held->public_id, $membership->public_id, $second->public_id, $secondSession],
        ]);

        sort($answers);
        $this->assertSame(['alreadyAssigned', 'done'], $answers);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-RACE-ASSIGN'))->count());
        $this->assertFalse($this->stored(HeldPayment::class)->whereKey($held->id)->sole()->isHeld());
    }

    public function test_an_admin_s_end_beside_the_company_s_own_report_of_it_ends_it_once(): void
    {
        ['email' => $email] = $this->member();
        $now = $this->app->make(ClockInterface::class)->now();
        $this->send($this->paymentReport('I-SUB-RACE-HANDEND', 'PAY-RACE-HANDEND', 2500, $email, $now->modify('-3 days')));
        $subscription = $this->subscription('I-SUB-RACE-HANDEND');
        [$admin] = $this->admin([Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $yesterday = MembershipTermDays::after($this->app->make(MembershipDays::class)->today(), -1);

        $answers = $this->runTogether([
            ['end', $subscription->public_id, $yesterday, 'Seen canceled at the company.', $admin->public_id],
            ['report', $this->plugin->id->value, 'I-SUB-RACE-HANDEND', $email, (string) $now->getTimestamp()],
        ]);

        $this->assertSame(['done', 'done'], $answers);
        $this->assertSame(LegacySubscriptionStatus::Ended, $this->subscription('I-SUB-RACE-HANDEND')->status());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'legacySubscription')->where('record_public_id', $subscription->public_id)->where('action', 'updated')->count(), 'It ends once.');
    }

    /**
     * An admin signed in with a second factor just proven, holding a role that gives the permissions.
     *
     * @param  list<Permission>  $permissions  What their role gives.
     * @return array{0: Person, 1: string} The admin, and their sign-in session's public id.
     */
    private function admin(array $permissions): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        $this->give($made['person'], $permissions);

        return [$made['person'], $made['session']->public_id];
    }

    /**
     * Do acts from several processes at once, and give what each printed.
     *
     * @param  list<list<string>>  $acts  What each process is given.
     * @return list<string>
     */
    private function runTogether(array $acts): array
    {
        $gate = 'test.gate:legacySubscriptionActs-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($acts as $values) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentLegacySubscriptionActs::command($values, self::CURRENCY, $this->folders->root, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
