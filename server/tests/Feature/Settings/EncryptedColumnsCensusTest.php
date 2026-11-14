<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Catalogue\HookName;
use App\Enums\SettingType;
use App\Services\Api\IdempotencyKeyStore;
use App\Services\Hooks\WebhookSubscriptions;
use App\Services\Integrations\ProviderStores;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\Settings\SettingsStore;
use App\Support\Api\IdempotencyClaim;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingView;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The census of the columns that hold values encrypted under the keyring (docs/design.md SEC-64): the
 * test fills every registered store through its own service, so it checks every store whatever ran
 * before it. Every column a store names holds an encrypted value, and every column of the migrated
 * database that holds one, a JSON column read as its text, is named by a registered store; otherwise a
 * retired key would be said free to leave while values still need it. The hand list of the files that
 * encrypt, in the one-off's own test, is the second guard.
 */
final class EncryptedColumnsCensusTest extends IntegrationsTestCase
{
    public function test_every_store_filled_through_its_own_service_reaches_a_column_holding_its_value_and_every_such_column_is_reached(): void
    {
        $this->fillEveryStore();
        $reached = [];
        foreach ($this->app->make(ReencryptableStores::class)->all() as $store) {
            foreach ($store->reaches() as $column) {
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

    /**
     * Put one value in every registered store, each through its own service.
     */
    private function fillEveryStore(): void
    {
        $actors = $this->app->make(ActorContext::class);
        $setting = new SettingDeclaration('census'.$this->ids->next()->value, SettingType::Text, '', true);
        $this->app->make(SettingDeclarations::class)->declare($setting);
        $provider = $this->enable($this->placeProvider(), settings: ['signingSecret' => 'census-secret']);
        $actors->actingAs(FakeActorContext::person(), function () use ($setting, $provider): void {
            DB::transaction(function () use ($setting, $provider): void {
                $this->assertInstanceOf(SettingView::class, $this->app->make(SettingsStore::class)->set($setting, 'census'));
                $this->app->make(ProviderStores::class)->for((int) $provider->recordId)->putSecret('census', 'census-store-secret');
                $this->app->make(WebhookSubscriptions::class)->add('https://example.org/census', [HookName::PersonCreated], false);
                $this->app->make(IdempotencyKeyStore::class)->keep(new IdempotencyClaim($this->ids->next()->value, 'census', 'key-'.bin2hex(random_bytes(6)), 'fingerprint'), new Response('{"census":true}', 201));
            });
            $person = $this->app->make(PersonFixture::class)->personWithEveryDetail();
            $factors = $this->app->make(SecondFactorService::class);
            $secret = $factors->newAuthenticator($person)->secret;
            $this->assertInstanceOf(FactorSetUp::class, $factors->setUpAuthenticator($person, 'Phone', $secret, (new Google2FA)->getCurrentOtp($secret)));
        });
        $names = array_map(static fn (ReencryptableStore $store): string => $store->name(), $this->app->make(ReencryptableStores::class)->all());
        $this->assertSame(['Settings', 'Token signing key pair', 'Kept idempotent answers', 'Audit trail kept-apart values', 'Outgoing webhook signing secrets', 'Provider secrets', 'Authenticator app secrets'], $names, 'A store added is filled here too.');
    }
}
