<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HookName;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Files\StoredFileType;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Purchases\PurchaseType;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Models\AccessCards\AccessCard;
use App\Models\Files\StoredFile;
use App\Models\Hardware\Hardware;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Services\Api\IdempotencyKeyStore;
use App\Services\Files\StoredFiles;
use App\Services\Hardware\HardwareService;
use App\Services\HardwareReleases\HardwareReleaseKeys;
use App\Services\Hooks\WebhookSubscriptions;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\PluginStores;
use App\Services\Payments\PaymentMethods;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Api\IdempotencyClaim;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FilesSettings;
use App\Support\Purchases\PurchaseTypes;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingView;
use Database\Fixtures\CheckoutFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Support\Facades\DB;
use Plugins\LocalDisk\LocalDiskStorage;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Purchases\TestPurchaseType;

/**
 * The census of the columns that hold values encrypted under the keyring (docs/design.md SEC-64): the
 * test fills every registered store through its own service, so it checks every store whatever ran
 * before it. Every column a store names holds an encrypted value, and every column of the migrated
 * database that holds one, a JSON column read as its text, is named by a registered store; otherwise a
 * retired key would be said free to leave while values still need it. The schema alone is read too:
 * every column named `encrypted_` is named by a registered store, with no value needed in it, so a new
 * one fails here whatever ran before. The hand list of the files that encrypt, in the one-off's own test,
 * is the third guard.
 */
final class EncryptedColumnsCensusTest extends IntegrationsTestCase
{
    public function test_every_store_filled_through_its_own_service_reaches_a_column_holding_its_value_and_every_such_column_is_reached(): void
    {
        $this->fillEveryStore();
        $reached = [];
        foreach ($this->app->make(ReencryptableStores::class)->all() as $store) {
            foreach ($store->listColumns() as $column) {
                $reached[$column] = $store;
            }
        }
        $columns = DB::select("SELECT table_name, column_name, data_type FROM information_schema.columns WHERE table_schema = current_schema() AND data_type IN ('text', 'character varying', 'jsonb', 'json') ORDER BY table_name, column_name");

        $holding = [];
        foreach ($columns as $column) {
            /** @var object{table_name: string, column_name: string, data_type: string} $column */
            $pattern = in_array($column->data_type, ['jsonb', 'json'], true) ? '%{enc:%' : '{enc:%';
            /** @var ?object{holds: bool} $holds */
            $holds = DB::selectOne('SELECT EXISTS (SELECT 1 FROM "'.$column->table_name.'" WHERE "'.$column->column_name.'"::text LIKE ?) AS holds', [$pattern]);
            if ($holds !== null && $holds->holds) {
                $holding[$column->table_name.'.'.$column->column_name] = true;
            }
        }

        $this->assertNotSame([], $reached);
        $empty = array_values(array_filter(array_keys($reached), static fn (string $column): bool => ! isset($holding[$column])));
        $this->assertSame([], $empty, 'A column a store names holds no encrypted value after every store was filled, so the census proved nothing of it.');
        $this->assertSame([], array_values(array_diff(array_keys($holding), array_keys($reached))), 'A column holds values encrypted under the keyring that no registered store reaches.');
    }

    public function test_every_column_named_as_encrypted_under_the_keyring_is_reached_by_a_registered_store_whether_or_not_it_holds_a_value(): void
    {
        $reached = [];
        foreach ($this->app->make(ReencryptableStores::class)->all() as $store) {
            foreach ($store->listColumns() as $column) {
                $reached[$column] = true;
            }
        }
        $named = [];
        foreach (DB::select("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name LIKE 'encrypted\\_%' ORDER BY table_name, column_name") as $column) {
            /** @var object{table_name: string, column_name: string} $column */
            $named[] = $column->table_name.'.'.$column->column_name;
        }

        $this->assertContains('settings.encrypted_value', $named, 'The schema is read.');
        $this->assertSame([], array_values(array_filter($named, static fn (string $column): bool => ! isset($reached[$column]))), 'A column named encrypted_ is reached by no registered store, so its values would keep a retired key in use unseen.');
    }

    /**
     * Put one value in every registered store, each through its own service.
     */
    private function fillEveryStore(): void
    {
        $actors = $this->app->make(ActorContext::class);
        $setting = new SettingDeclaration('census'.$this->ids->next()->value, SettingType::Text, '', true);
        $this->app->make(SettingDeclarations::class)->declare($setting, SettingGroup::SysSettings);
        $plugin = $this->enable($this->placePlugin(), settings: ['signingSecret' => 'census-secret']);
        $storage = $this->enable($this->placeStorage(), settings: [LocalDiskStorage::FOLDER_SETTING => $this->newFolder()]);
        $this->swap(FakePaymentGateway::class, new FakePaymentGateway);
        $payments = $this->enable($this->placePlugin([
            'capability' => Capability::PaymentInterface->value, 'contractVersion' => PaymentInterface::VERSION, 'class' => FakePaymentPlugin::class,
            'abilities' => [PaymentAbility::ChargesPaymentMethods->value], 'services' => [ClockInterface::class], 'presents' => 'fields', 'checkoutScript' => 'checkout.js',
            'scriptHosts' => [FakePaymentGateway::FIELDS_HOST], 'frameHosts' => [FakePaymentGateway::FIELDS_HOST], 'connectHosts' => [FakePaymentGateway::API_HOST],
        ]), settings: [FakePaymentPlugin::SECRET_SETTING => 'census-payments']);
        $purpose = new FilePurpose('census'.$this->ids->next()->value, Person::class, [StoredFileType::Text], 1_000, true);
        $this->app->make(FilePurposes::class)->declare($purpose);
        $actors->actingAs(FakeActorContext::person(), function () use ($setting, $plugin, $storage, $purpose, $payments): void {
            $owner = $this->app->make(PersonFixture::class)->person();
            DB::transaction(function () use ($setting, $plugin, $storage, $purpose, $owner, $payments): void {
                $this->assertInstanceOf(SettingView::class, $this->app->make(SettingsStore::class)->set($setting, 'census'));
                $this->app->make(PluginStores::class)->for((int) $plugin->recordId)->putSecret('census', 'census-store-secret');
                $this->app->make(WebhookSubscriptions::class)->add('https://example.org/census', [HookName::PersonCreated]);
                $this->app->make(IncomingWebhookRows::class)->store((int) $plugin->recordId, 'census', new IncomingWebhook('{"census":true}', 'application/json', [], new \DateTimeImmutable), '{"census":true}', true, [], 'census');
                $this->app->make(IdempotencyKeyStore::class)->keep(new IdempotencyClaim($this->ids->next()->value, 'census', 'key-'.bin2hex(random_bytes(6)), 'fingerprint'), new Response('{"census":true}', 201));
                $files = $this->app->make(SettingDeclarations::class)->find(FilesSettings::PLUGIN);
                $this->assertInstanceOf(SettingDeclaration::class, $files);
                $this->assertInstanceOf(SettingView::class, $this->app->make(SettingsStore::class)->set($files, $storage->id->value));
                // The process read its settings once, before this one was set, as a request does; the file is kept as the next request would keep it, so the
                // storage plugin named is the one chosen whatever other storage plugins earlier classes of the run left in use.
                $this->app->make(StoredSettings::class)->refresh();
                // The saved method first: its lock comes before the file's hold of its owner, the ledger's one order.
                $this->assertInstanceOf(PaymentMethod::class, $this->app->make(PaymentMethods::class)->save($owner, $payments, new SavedPaymentMethod('fake-pm-succeeded-census', PaymentMethodType::Card)));
                $kept = $this->app->make(StoredFiles::class)->keep($purpose->key, $owner, $this->text('census'));
                $this->assertInstanceOf(StoredFile::class, $kept, $kept instanceof StoredFile ? '' : $kept->message);
                $this->app->make(PaymentMethods::class)->orderRemovalOfToken($payments, new SavedPaymentMethod('fake-pm-succeeded-census-refused', PaymentMethodType::Card));
                $checkouts = $this->app->make(CheckoutFixture::class);
                $saving = $checkouts->methodCheckout($owner, $payments, CheckoutMethodSaving::Replace);
                $checkouts->completed($saving, ['checkout' => FakePaymentPlugin::checkoutId($saving->view->checkout->charge_reference), 'testOutcome' => 'succeeded']);
                $number = AccessCardNumber::parse('census'.bin2hex(random_bytes(8)));
                $this->assertNotNull($number);
                $this->assertInstanceOf(AccessCard::class, $this->app->make(AccessCards::class)->assign($owner, $number, 'Census card', null, ActedBy::system()));
            });
            // A key in place already, made by a test before, stands as well.
            $this->app->make(HardwareReleaseKeys::class)->make(HardwareType::Reader);
            $pieces = $this->app->make(HardwareService::class);
            $camera = $pieces->add('Census camera '.$this->ids->next()->value, HardwareType::CameraBarcodeReader, ActedBy::system());
            $this->assertInstanceOf(Hardware::class, $camera);
            $this->assertInstanceOf(Hardware::class, $pieces->setSettings($camera, ['address' => '192.0.2.20', 'password' => 'census-camera']));
            $types = new PurchaseTypes;
            $types->add(PurchaseType::SessionRegistration, static fn (): TestPurchaseType => new TestPurchaseType);
            $this->swap(PurchaseTypes::class, $types);
            $this->app->make(PurchaseFixture::class)->made([]);
            $person = $this->app->make(PersonFixture::class)->personWithEveryDetail();
            $factors = $this->app->make(SecondFactorService::class);
            $secret = $factors->newAuthenticator($person)->secret;
            $this->assertInstanceOf(FactorSetUp::class, $factors->setUpAuthenticator($person, 'Phone', $secret, (new Google2FA)->getCurrentOtp($secret)));
        });
        $names = array_map(static fn (ReencryptableStore $store): string => $store->name(), $this->app->make(ReencryptableStores::class)->all());
        $this->assertSame(['Settings', 'Token signing key pair', 'Access card numbers', 'Access card digest key', 'Kept idempotent answers', 'Audit trail kept-apart values', 'Checkout entries waiting', 'Stored file keys', 'Hardware release signing keys', 'Hardware secret settings', 'Outgoing webhook signing secrets', 'Kept incoming calls', 'Incoming call record digest key', 'Plugin secrets', 'Saved payment method tokens', 'Purchase details waiting', 'Authenticator app secrets'], $names, 'A store added is filled here too.');
    }

    /**
     * Place a plugin folder of the local disk store's own manifest under a name of the test's own.
     *
     * @return string The plugin's name.
     */
    private function placeStorage(): string
    {
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        unset($manifest['name']);

        return $this->placePlugin([...$manifest, 'webhook' => null]);
    }

    /**
     * A new folder of the test's own, outside the application's folders.
     */
    private function newFolder(): string
    {
        $folder = sys_get_temp_dir().'/census-files-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);

        return (string) realpath($folder);
    }

    /**
     * A stream that holds some text.
     *
     * @param  string  $text  What it holds.
     */
    private function text(string $text): \SplFileObject
    {
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($text);
        $stream->rewind();

        return $stream;
    }
}
