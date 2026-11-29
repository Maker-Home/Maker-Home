<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\OperatorFacts;
use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\HardwareService;
use App\Services\Hooks\WebhookSender;
use App\Services\Hooks\WebhookSigningSecrets;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\ActedBy;
use App\Support\Hooks\WebhookSignature;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ReencryptableStores;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorFacts;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\OneValueStore;
use Tests\Support\Settings\RunningProcesses;
use Tests\Support\Settings\SystemAdminFor;

/**
 * The outgoing webhooks' signing secrets are encrypted again by `mh oneoff reencrypt-secrets` after the
 * master key is replaced (docs/design.md SEC-64, INT-8): the run counts them, writes them under the
 * current key through the audit path, and every delivery after it is signed with the same secret. A
 * piece of hardware's own subscription is among them (HW-7).
 */
final class WebhookSigningSecretsTest extends HooksTestCase
{
    public function test_the_hooks_part_registers_its_signing_secrets_as_a_store_that_encrypts_again(): void
    {
        $stores = array_values(array_filter($this->app->make(ReencryptableStores::class)->all(), static fn (ReencryptableStore $store): bool => $store->name() === 'Outgoing webhook signing secrets'));

        $this->assertCount(1, $stores);
        $this->assertInstanceOf(WebhookSigningSecrets::class, $stores[0]);
        $this->assertTrue($stores[0]->canReencrypt());
    }

    public function test_a_secret_made_under_a_retired_key_is_counted_encrypted_again_and_still_signs_the_same(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        [$adminId, $admin] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->useKeyring(new Keyring($retired, [], $random));
        [$first, $firstSecret] = $this->subscribe($adminId, $admin, [HookName::PersonCreated]);
        [$second] = $this->subscribe($adminId, $admin, [HookName::RoleEnded], address: $this->otherListener);
        $reader = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function (): mixed {
            $adder = $this->app->make(PersonFixture::class)->person();
            $reader = $this->app->make(HardwareService::class)->add('Reader', HardwareType::Reader, ActedBy::person($adder));
            $this->assertInstanceOf(Hardware::class, $reader);
            DeviceKeys::make($this->app, $reader, $adder->publicId());

            return $reader;
        });
        $readers = (string) DB::table('webhook_subscriptions')->where('hardware_id', $reader->id)->value('public_id');
        $this->assertStringStartsWith('{enc:7.1}', $this->stored($first));
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $stores = new ReencryptableStores;
        $stores->add('webhookSigningSecrets', fn (): ReencryptableStore => new OneValueStore($this->app->make(WebhookSigningSecrets::class), [$first, $second, $readers]));
        $this->app->instance(ReencryptableStores::class, $stores);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $this->resetArtisan();

        $forPerson = SystemAdminFor::make($this->app);
        RunningProcesses::onKeyOf($this->app, $this->app->make(Keyring::class));

        [$dryExit, $dryOutput] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        $afterDryRun = $this->stored($first);
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $forPerson->public_id]);

        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString($first, $dryOutput);
        $this->assertStringStartsWith('{enc:7.1}', $afterDryRun, 'A dry run writes nothing.');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Encrypted again: 3.', $output);
        $this->assertStringStartsWith('{enc:8.1}', $this->stored($first));
        $this->assertStringStartsWith('{enc:8.1}', $this->stored($second));
        $this->assertStringStartsWith('{enc:8.1}', $this->stored($readers), 'A piece of hardware\'s own subscription is encrypted again with the rest.');
        $entry = DB::table('audit_entries')->where('record_public_id', $first)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $forPerson->public_id], [$entry->actor_type, $entry->for_person_id]);
        $calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $calls);
        $this->app->forgetInstance(WebhookSender::class);
        $this->announce(HookName::PersonCreated, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $call = $calls->callsTo($this->listener)[0] ?? null;
        $this->assertNotNull($call);
        $this->assertTrue(WebhookSignature::verify($firstSecret, $call['headers'][WebhookSignature::TIMESTAMP_HEADER], $call['body'], $call['headers'][WebhookSignature::SIGNATURE_HEADER]), 'The receiver verifies with the secret it was given.');
    }

    /**
     * A subscription's stored secret, as the table holds it.
     *
     * @param  string  $subscriptionId  The subscription's public id.
     */
    private function stored(string $subscriptionId): string
    {
        return (string) DB::table('webhook_subscriptions')->where('public_id', $subscriptionId)->value('encrypted_signing_secret');
    }

    /**
     * Run on a keyring of the test's own from here on: what holds the keyring is made again.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
        $this->app->forgetInstance(WebhookSubscriptions::class);
        $this->app->forgetInstance(WebhookSender::class);
        $this->resetArtisan();
    }

    /**
     * Make the commands again, with what the container holds now.
     */
    private function resetArtisan(): void
    {
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->setArtisan(null);
    }
}
