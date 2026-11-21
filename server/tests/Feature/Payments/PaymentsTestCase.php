<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Payments\RecordHandedOverMethodsRequest;
use App\Jobs\Payments\SettlePendingCharges;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeSettling;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\MethodWorker;
use App\Services\Payments\PaymentMethods;
use App\Services\Payments\PaymentsReader;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\PaymentsQueue;
use Database\Fixtures\PaymentsFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Ledger\LedgerTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\DevelopmentPlugins\SamplePayments\SamplePayments;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MemoryLogger;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The base of the payments part's integration and operation tests, on the ledger's base: real people,
 * callers and permission function, real ledger rows, and payment plugins placed in folders of the
 * test's own, handed out by the real registry inside their guard. The fake payment company is shared by
 * every fake plugin the test is handed, so a test reads what the company took. The worker's jobs go on
 * a queue of the test's own, and a test works them as the worker would, as a job.
 */
abstract class PaymentsTestCase extends LedgerTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'payment-call-secret';

    protected FakePaymentCompany $company;

    protected PluginScript $script;

    protected TestPluginFolders $folders;

    protected PaymentsFixture $payments;

    protected string $queue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The charger is tested by itself: a part's own follow-up of an origin, such as the renewal's, is set
        // aside, and a test registers its recording one.
        $this->app->instance(ChargeFollowUps::class, new ChargeFollowUps);
        $this->company = new FakePaymentCompany;
        $this->app->instance(FakePaymentCompany::class, $this->company);
        $this->script = new PluginScript;
        $this->app->instance(PluginScript::class, $this->script);
        $this->folders = new TestPluginFolders;
        $this->queue = 'pluginCalls-'.bin2hex(random_bytes(6));
        $this->app->instance(PaymentsQueue::class, new PaymentsQueue($this->queue));
        $this->readFolders();
        $this->payments = $this->app->make(PaymentsFixture::class);
    }

    /**
     * Call an operation, forgetting the payments part's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, RecordHandedOverMethodsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Place the fake payment plugin, in use, with what the test changes of its manifest.
     *
     * @param  array<string, mixed>  $changes  What differs from the fake's manifest.
     * @param  PluginState  $state  Its state.
     */
    protected function fakePlugin(array $changes = [], PluginState $state = PluginState::InUse): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => Capability::PaymentInterface->value,
            'contractVersion' => PaymentInterface::VERSION,
            'class' => FakePaymentPlugin::class,
            'abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, PaymentAbility::cases()),
            'services' => [ClockInterface::class],
            'presents' => 'fields',
            'checkoutScript' => 'checkout.js',
            'scriptHosts' => [FakePaymentCompany::FIELDS_HOST],
            'frameHosts' => [FakePaymentCompany::FIELDS_HOST],
            'connectHosts' => [FakePaymentCompany::API_HOST],
            ...$changes,
        ]);
        $this->readFolders();

        return $this->enable($name, $state, [FakePaymentPlugin::SECRET_SETTING => self::SECRET]);
    }

    /**
     * Place the development payment plugin, in use.
     */
    protected function samplePlugin(): InstalledPlugin
    {
        $manifest = json_decode((string) file_get_contents(base_path('tests/Support/Integrations/DevelopmentPlugins/SamplePayments/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        unset($manifest['name']);
        $name = $this->folders->place([...$manifest, 'class' => SamplePayments::class, 'webhook' => null]);
        copy(base_path('tests/Support/Integrations/DevelopmentPlugins/SamplePayments/checkout.js'), $this->folders->root.'/'.$name.'/checkout.js');
        $this->readFolders();

        return $this->enable($name);
    }

    /**
     * Give a plugin a state, and settings first, as an admin would. A plugin put in use is given a yes in
     * every column of the payment settings, unless the test says otherwise, so the tests of other things pay
     * through it; one wound down or switched off is taken out of the matrix first, as an admin would.
     *
     * @param  string  $name  The plugin's name.
     * @param  PluginState  $state  Its state.
     * @param  array<string, string|int|float|bool|null>  $settings  Its settings.
     * @param  bool  $everyUse  Whether a plugin put in use is given a yes in every column.
     */
    protected function enable(string $name, PluginState $state = PluginState::InUse, array $settings = [], bool $everyUse = true): InstalledPlugin
    {
        $administration = $this->app->make(PluginAdministration::class);
        if (! $state->takesOnNew()) {
            GivenPaymentPluginUses::remove($this->settings, $this->installed($name));
        }

        $changed = DB::transaction(function () use ($administration, $name, $state, $settings): InstalledPlugin {
            if ($settings !== []) {
                $this->assertInstanceOf(InstalledPlugin::class, $administration->changeSettings($this->installed($name), $settings));
            }
            $changed = $administration->changeState($this->installed($name), $state);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        });
        if ($state->takesOnNew() && $everyUse && $changed->manifest->capability === Capability::PaymentInterface) {
            GivenPaymentPluginUses::give($this->settings, $changed);
        }

        return $changed;
    }

    /**
     * A plugin as installed now, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function installed(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }

    /**
     * The plugin as the registry hands it, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    protected function handed(InstalledPlugin $plugin): GuardedPaymentPlugin
    {
        $handed = $this->app->make(PluginRegistry::class)->paymentPlugin($plugin, PluginWork::New);
        $this->assertInstanceOf(GuardedPaymentPlugin::class, $handed);

        return $handed;
    }

    /**
     * A token the fake company holds, whose charges end as a word chooses.
     *
     * @param  string  $word  `succeeded`, `pending` or a reason of failure.
     * @param  ?int  $expiryYear  The year it expires; three years on when null.
     * @param  int  $expiryMonth  The month it expires.
     */
    protected function fakeMethod(string $word = 'succeeded', ?int $expiryYear = null, int $expiryMonth = 12): PaymentSavedMethod
    {
        $token = 'fake-pm-'.$word.'-'.bin2hex(random_bytes(4));

        return $this->company->methods[$token] = new PaymentSavedMethod($token, PaymentMethodType::Card, 'Fake', '4242', $expiryMonth, $expiryYear ?? ((int) $this->app->make(ClockInterface::class)->now()->format('Y') + 3));
    }

    /**
     * A token saved through a checkout of a plugin that charges nothing, its later charges ending as a word chooses.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $later  How its later charges end.
     */
    protected function checkoutMethod(InstalledPlugin $plugin, string $later = 'succeeded'): PaymentSavedMethod
    {
        $payments = $this->handed($plugin);
        $reference = 'save-'.bin2hex(random_bytes(10));
        $request = new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(0, self::CURRENCY), true, 'Saving a method', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12)));
        $start = $payments->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $outcome = $payments->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, $request->amount, true, 'Saving a method', ['checkout' => $start->companyReference, 'testOutcome' => 'succeeded', 'laterOutcome' => $later], $start->companyReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertNotNull($outcome->savedMethod);

        return $outcome->savedMethod;
    }

    /**
     * A person's saved method at a payment company, whose charges end as a word chooses.
     *
     * @param  Person  $person  Whose.
     * @param  InstalledPlugin  $plugin  The fake plugin.
     * @param  string  $word  How its charges end.
     */
    protected function savedFake(Person $person, InstalledPlugin $plugin, string $word = 'succeeded'): PaymentMethod
    {
        return $this->payments->savedMethod($person, $plugin, $this->fakeMethod($word));
    }

    /**
     * Work the jobs of the test's queue as the worker would, each as a job and outside any transaction,
     * the oldest first, until none is left that is due by the test's clock: a job pushed with a wait is
     * worked once the clock is moved past it.
     *
     * @return int How many were worked.
     */
    protected function work(): int
    {
        $worked = 0;
        while (($row = DB::table('jobs')->where('queue', $this->queue)->where('available_at', '<=', now()->getTimestamp())->orderBy('id')->first(['id', 'payload'])) !== null) {
            $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
            $command = unserialize((string) ($payload['data']['command'] ?? ''));
            DB::table('jobs')->where('id', $row->id)->delete();
            $handle = [$command, 'handle'];
            $this->assertIsCallable($handle);
            $this->actors->actingAs(FakeActorContext::job('queuedJob:payments'), fn (): mixed => $this->app->call($handle));
            $worked++;
        }

        return $worked;
    }

    /**
     * Give the payments part's workers a logger that records in memory, from now on.
     */
    protected function recordedLog(): MemoryLogger
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        foreach ([ChargeWorker::class, ChargeSettling::class, MethodWorker::class] as $logs) {
            $this->app->forgetInstance($logs);
        }

        return $log;
    }

    /**
     * Run the job that hands what waits on a plugin back to the worker, as the scheduler does.
     */
    protected function settle(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:settlePendingCharges'), fn (): mixed => $this->app->call([new SettlePendingCharges, 'handle']));
    }

    /**
     * How many jobs wait on the test's queue for one charge: the settling job pushes every charge that
     * waits, another test's left behind among them.
     *
     * @param  string  $chargeId  The charge's public id.
     */
    protected function jobsFor(string $chargeId): int
    {
        return DB::table('jobs')->where('queue', $this->queue)->where('payload', 'like', '%'.$chargeId.'%')->count();
    }

    /**
     * How many jobs wait on the test's queue.
     */
    protected function waiting(): int
    {
        return DB::table('jobs')->where('queue', $this->queue)->count();
    }

    /**
     * Read the plugin folders again: the test's own and the test support folder's.
     */
    private function readFolders(): void
    {
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        foreach ([PaymentMethods::class, Charger::class, ChargeWorker::class, ChargeSettling::class, MethodWorker::class, PaymentsReader::class, PaymentsFixture::class] as $holdsRegistry) {
            $this->app->forgetInstance($holdsRegistry);
        }
        $this->payments = $this->app->make(PaymentsFixture::class);
    }
}
