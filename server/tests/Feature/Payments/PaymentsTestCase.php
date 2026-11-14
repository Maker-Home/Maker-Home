<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\ProviderState;
use App\Enums\Integrations\ProviderWork;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Payments\RecordHandedOverMethodsRequest;
use App\Jobs\Payments\SettlePendingCharges;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\GuardedPaymentProvider;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\MethodWorker;
use App\Services\Payments\PaymentMethods;
use App\Services\Payments\PaymentsReader;
use App\Support\Integrations\InstalledProvider;
use App\Support\Memberships\Money;
use App\Support\Payments\PaymentsQueue;
use Database\Fixtures\PaymentsFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Ledger\LedgerTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\DevelopmentProviders\SamplePayments\SamplePayments;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentProvider;
use Tests\Support\Integrations\ProviderScript;
use Tests\Support\Integrations\TestProviderFolders;

/**
 * The base of the payments part's integration and operation tests, on the ledger's base: real people,
 * callers and permission function, real ledger rows, and payment providers placed in folders of the
 * test's own, handed out by the real registry inside their guard. The fake payment company is shared by
 * every fake provider the test is handed, so a test reads what the company took. The worker's jobs go on
 * a queue of the test's own, and a test works them as the worker would, as a job.
 */
abstract class PaymentsTestCase extends LedgerTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'payment-call-secret';

    protected FakePaymentCompany $company;

    protected ProviderScript $script;

    protected TestProviderFolders $folders;

    protected PaymentsFixture $payments;

    protected string $queue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->company = new FakePaymentCompany;
        $this->app->instance(FakePaymentCompany::class, $this->company);
        $this->script = new ProviderScript;
        $this->app->instance(ProviderScript::class, $this->script);
        $this->folders = new TestProviderFolders;
        $this->queue = 'providerCalls-'.bin2hex(random_bytes(6));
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
     * Place the fake payment provider, in use, with what the test changes of its manifest.
     *
     * @param  array<string, mixed>  $changes  What differs from the fake's manifest.
     * @param  ProviderState  $state  Its state.
     */
    protected function fakeProvider(array $changes = [], ProviderState $state = ProviderState::InUse): InstalledProvider
    {
        $name = $this->folders->place([
            'capability' => Capability::PaymentProvider->value,
            'contractVersion' => PaymentProvider::VERSION,
            'class' => FakePaymentProvider::class,
            'abilities' => array_map(static fn (PaymentProviderAbility $ability): string => $ability->value, PaymentProviderAbility::cases()),
            'services' => [ClockInterface::class],
            'presents' => 'fields',
            'checkoutScript' => 'checkout.js',
            'scriptHosts' => [FakePaymentCompany::FIELDS_HOST],
            'frameHosts' => [FakePaymentCompany::FIELDS_HOST],
            'connectHosts' => [FakePaymentCompany::API_HOST],
            ...$changes,
        ]);
        $this->readFolders();

        return $this->enable($name, $state, [FakePaymentProvider::SECRET_SETTING => self::SECRET]);
    }

    /**
     * Place the development payment provider, in use.
     */
    protected function sampleProvider(): InstalledProvider
    {
        $manifest = json_decode((string) file_get_contents(base_path('tests/Support/Integrations/DevelopmentProviders/SamplePayments/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        unset($manifest['name']);
        $name = $this->folders->place([...$manifest, 'class' => SamplePayments::class, 'webhook' => null]);
        copy(base_path('tests/Support/Integrations/DevelopmentProviders/SamplePayments/checkout.js'), $this->folders->root.'/'.$name.'/checkout.js');
        $this->readFolders();

        return $this->enable($name);
    }

    /**
     * Give a provider a state, and settings first, as an admin would.
     *
     * @param  string  $name  The provider's name.
     * @param  ProviderState  $state  Its state.
     * @param  array<string, string|int|float|bool|null>  $settings  Its settings.
     */
    protected function enable(string $name, ProviderState $state = ProviderState::InUse, array $settings = []): InstalledProvider
    {
        $administration = $this->app->make(ProviderAdministration::class);

        return DB::transaction(function () use ($administration, $name, $state, $settings): InstalledProvider {
            if ($settings !== []) {
                $this->assertInstanceOf(InstalledProvider::class, $administration->changeSettings($this->installed($name), $settings));
            }
            $changed = $administration->changeState($this->installed($name), $state);
            $this->assertInstanceOf(InstalledProvider::class, $changed);

            return $changed;
        });
    }

    /**
     * A provider as installed now, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function installed(string $name): InstalledProvider
    {
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === $name) {
                return $provider;
            }
        }
        $this->fail("No provider {$name} is installed.");
    }

    /**
     * The provider as the registry hands it, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    protected function handed(InstalledProvider $provider): GuardedPaymentProvider
    {
        $handed = $this->app->make(ProviderRegistry::class)->paymentProvider($provider, ProviderWork::New);
        $this->assertInstanceOf(GuardedPaymentProvider::class, $handed);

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

        return $this->company->methods[$token] = new PaymentSavedMethod($token, PaymentMethodKind::Card, 'Fake', '4242', $expiryMonth, $expiryYear ?? ((int) $this->app->make(ClockInterface::class)->now()->format('Y') + 3));
    }

    /**
     * A token saved through a checkout of a provider that charges nothing, its later charges ending as a word chooses.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  string  $later  How its later charges end.
     */
    protected function checkoutMethod(InstalledProvider $provider, string $later = 'succeeded'): PaymentSavedMethod
    {
        $payments = $this->handed($provider);
        $reference = 'save-'.bin2hex(random_bytes(10));
        $request = new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(0, self::CURRENCY), true, 'Saving a method', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12)));
        $start = $payments->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $outcome = $payments->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, $request->amount, true, 'Saving a method', ['checkout' => $start->providerReference, 'testOutcome' => 'succeeded', 'laterOutcome' => $later], $start->providerReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertNotNull($outcome->savedMethod);

        return $outcome->savedMethod;
    }

    /**
     * A person's saved method at a provider, whose charges end as a word chooses.
     *
     * @param  Person  $person  Whose.
     * @param  InstalledProvider  $provider  The fake provider.
     * @param  string  $word  How its charges end.
     */
    protected function savedFake(Person $person, InstalledProvider $provider, string $word = 'succeeded'): PaymentMethod
    {
        return $this->payments->savedMethod($person, $provider, $this->fakeMethod($word));
    }

    /**
     * Work the jobs of the test's queue as the worker would, each as a job and outside any transaction,
     * the oldest first, until none is left.
     *
     * @return int How many were worked.
     */
    protected function work(): int
    {
        $worked = 0;
        while (($row = DB::table('jobs')->where('queue', $this->queue)->orderBy('id')->first(['id', 'payload'])) !== null) {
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
     * Run the job that hands what waits on a provider back to the worker, as the scheduler does.
     */
    protected function settle(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:settlePendingCharges'), fn (): mixed => $this->app->call([new SettlePendingCharges, 'handle']));
    }

    /**
     * How many jobs wait on the test's queue.
     */
    protected function waiting(): int
    {
        return DB::table('jobs')->where('queue', $this->queue)->count();
    }

    /**
     * Read the provider folders again: the test's own and the test support folder's.
     */
    private function readFolders(): void
    {
        $this->app->instance(ProviderFolders::class, new ProviderFolders([$this->folders->root, base_path('tests/Support/Integrations/Providers')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(ProviderRegistry::class);
        foreach ([PaymentMethods::class, Charger::class, ChargeWorker::class, MethodWorker::class, PaymentsReader::class, PaymentsFixture::class] as $holdsRegistry) {
            $this->app->forgetInstance($holdsRegistry);
        }
        $this->payments = $this->app->make(PaymentsFixture::class);
    }
}
