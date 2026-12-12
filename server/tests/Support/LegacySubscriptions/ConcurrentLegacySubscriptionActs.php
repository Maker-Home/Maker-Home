<?php

declare(strict_types=1);

namespace Tests\Support\LegacySubscriptions;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Integrations\SubscriptionReportType;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\LegacySubscriptions\HeldPayments;
use App\Services\LegacySubscriptions\LegacySubscriptionChanges;
use App\Services\LegacySubscriptions\LegacySubscriptionPathResolver;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\StaticSettings;

/**
 * A process of its own that does one act on a legacy subscription at the same moment as others, for the
 * tests of acts sent together: an admin assigning a held payment, an admin recording an end, or the payment
 * company's report of an end handed to the core as the worker of an incoming call does. Started as
 * `php -r` with the run's environment, the organization's currency and the test's own plugin folders; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * does the act inside a transaction of its own and prints `done`, or the refusal's code.
 *
 * It is given the act and what the act takes: `assign` with the held payment's and the membership's public
 * ids and the admin's person's and sign-in session's; `end` with the subscription's public id, the day and
 * the note and the admin's person's id; `report` with the plugin's public id, the subscription's id at the
 * company, the payer's email address and the moment of the end, as seconds.
 */
final class ConcurrentLegacySubscriptionActs
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  list<string>  $values  The act, then what it takes, in the order above.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(array $values, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$values, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and do the act.
     *
     * @param  list<string>  $values  The act, then what it takes.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or what the act names is not there.
     */
    public static function run(array $values, string $currency, string $folders, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $app->instance(FakePaymentGateway::class, new FakePaymentGateway);
        $act = self::act($app, $values);
        $database = $app->make(ConnectionInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $answer = $database->transaction($act);
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'done');
    }

    /**
     * The act, ready to run in a transaction, with who it is done by set.
     *
     * @param  Application  $app  The application.
     * @param  list<string>  $values  The act, then what it takes.
     * @return \Closure(): (object|true) What it answers: the record it changed, true, or a refusal.
     *
     * @throws \RuntimeException When what the act names is not there.
     */
    private static function act(Application $app, array $values): \Closure
    {
        switch ($values[0]) {
            case 'assign':
                [, $heldId, $membershipId, $personId, $sessionId] = $values;
                $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person($personId)));
                $caller = new Caller(CredentialType::Token, self::id($personId), self::id($sessionId), [TokenScope::Everything]);
                $held = $app->make(HeldPayments::class);
                $payment = $held->find($heldId) ?? throw new \RuntimeException('No such held payment.');

                return static fn (): object => $held->assign($payment, $membershipId, $caller);
            case 'end':
                [, $subscriptionId, $day, $note, $personId] = $values;
                $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person($personId)));
                $changes = $app->make(LegacySubscriptionChanges::class);
                $subscription = $app->make(LegacySubscriptionPathResolver::class)->resolve($subscriptionId, []) ?? throw new \RuntimeException('No such subscription.');

                return static fn (): object => $changes->end($subscription, $day, $note);
            default:
                [, $pluginId, $subscriptionKey, $email, $at] = $values;
                $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:workIncomingWebhooks')));
                $plugin = $app->make(PluginRegistry::class)->find($pluginId) ?? throw new \RuntimeException('No such plugin.');
                $report = new SubscriptionReport(SubscriptionReportType::Ended, $subscriptionKey, new \DateTimeImmutable('@'.$at), providerStatus: 'subscr_cancel', payerAddress: $email);
                $taker = $app->make(SubscriptionReports::class);

                return static fn (): true|Refusal => $taker->record($plugin, $report);
        }
    }

    /**
     * A public id given as text.
     *
     * @param  string  $value  The id.
     *
     * @throws \RuntimeException For text that is not one.
     */
    private static function id(string $value): PublicId
    {
        $id = PublicId::fromText($value);

        return $id instanceof PublicId ? $id : throw new \RuntimeException('Not a public id.');
    }
}
