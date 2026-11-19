<?php

declare(strict_types=1);

namespace Tests\Support\InstructorPay;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Services\InstructorPay\InstructorPaymentReader;
use App\Services\InstructorPay\InstructorPayments;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which the treasurer records or voids a payment to an instructor at the same moment
 * as another, for the tests of things sent together. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * records the payment and prints `recorded`, or voids it and prints `voided`, or prints the code of the
 * refusal. An exception is left to end the
 * process with its message, which the test reads as a failure.
 */
final class ConcurrentInstructorPayment
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $instructorId  The public id of the instructor paid.
     * @param  list<string>  $earningIds  The public ids of the lines.
     * @param  string  $personId  The public id of who records it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $instructorId, array $earningIds, string $personId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($instructorId, true).', '.var_export($earningIds, true).', '.var_export($personId, true).', '.var_export($gate, true).');';
    }

    /**
     * The `php -r` code that starts one that voids a payment.
     *
     * @param  string  $paymentId  The public id of the payment.
     * @param  string  $personId  The public id of who voids it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function voiding(string $paymentId, string $personId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::runVoid('.var_export($paymentId, true).', '.var_export($personId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and void the payment.
     *
     * @param  string  $paymentId  The payment's public id.
     * @param  string  $personId  The public id of who voids it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function runVoid(string $paymentId, string $personId, string $gate): void
    {
        $app = self::booted();
        $payment = $app->make(InstructorPaymentReader::class)->find($paymentId) ?? throw new \RuntimeException('No such payment.');
        $by = $app->make(PersonRecords::class)->find($personId) ?? throw new \RuntimeException('No such person.');
        $payments = $app->make(InstructorPayments::class);
        self::atTheGate($app, $gate);
        $voided = $payments->void($payment, 'Recorded by mistake.', ActedBy::person($by));
        fwrite(STDOUT, $voided instanceof Refusal ? $voided->code->value : 'voided');
    }

    /**
     * Boot the application, wait at the gate and record it.
     *
     * @param  string  $instructorId  The instructor's public id.
     * @param  list<string>  $earningIds  The lines' public ids.
     * @param  string  $personId  The public id of who records it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nobody.
     */
    public static function run(string $instructorId, array $earningIds, string $personId, string $gate): void
    {
        $app = self::booted();
        $people = $app->make(PersonRecords::class);
        $instructor = $people->find($instructorId) ?? throw new \RuntimeException('No such instructor.');
        $by = $people->find($personId) ?? throw new \RuntimeException('No such person.');
        $payments = $app->make(InstructorPayments::class);
        $today = $app->make(MembershipDays::class)->today();
        self::atTheGate($app, $gate);
        $recorded = $payments->record($instructor, $earningIds, LedgerOutsideMethod::Check, '1042', $today, null, ActedBy::person($by));
        fwrite(STDOUT, $recorded instanceof Refusal ? $recorded->code->value : 'recorded');
    }

    /**
     * The application booted, with the settings' defaults and a person acting.
     */
    private static function booted(): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));

        return $app;
    }

    /**
     * Say `ready` and wait at the gate until the test opens it.
     *
     * @param  Application  $app  The application.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    private static function atTheGate(Application $app, string $gate): void
    {
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
    }
}
