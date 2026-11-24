<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PluginState;
use App\Models\EventListings\EventPublisherDefault;
use App\Services\Audit\MigrationWindow;
use App\Services\EventListings\EventPublisherDefaultsTable;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Each place's default by type of event (docs/design.md EVT-38, API-22): set whole by whoever manages
 * events, a person or an integration key, which the audit records; a repeat writes nothing; a plugin that
 * is no place is not found; the list of places answers each one's; while the migration that adds the
 * table is pending every place posts every type; the record passes the census; and the migration that
 * forgets the kept answers of an event whose answer gained its listings.
 */
final class EventPublisherDefaultsTest extends EventListingsTestCase
{
    /** The migration that forgets the kept answers, by its file. */
    private const string KEPT_ANSWERS_MIGRATION = 'database/migrations/2026_11_19_674101_forget_the_kept_answers_of_an_event_without_its_listings.php';

    public function test_a_person_sets_a_places_defaults_once_and_the_list_answers_them(): void
    {
        $publisher = $this->publisher();
        [$admin, $headers] = $this->admin();

        $first = $this->set($publisher, ['class' => false, 'generalEvent' => true], $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $entries = $this->entries($publisher);
        $second = $this->set($publisher, ['class' => false, 'generalEvent' => true], $headers)->assertStatus(200);

        $this->assertSame(['id' => $publisher->id->value, 'name' => $publisher->name(), 'defaults' => ['class' => false, 'generalEvent' => true]], ApiTestCase::withoutTags($first->json()));
        $this->assertSame($first->json(), $second->json());
        $this->assertSame($entries, $this->entries($publisher), 'The repeat writes nothing.');
        $this->assertSame(2, $this->stored(EventPublisherDefault::class)->where('plugin_id', $publisher->recordId)->count(), 'Both rows are written.');
        $this->assertSame($admin->public_id, DB::table('audit_entries')->where('record_type', 'eventPublisherDefault')->whereIn('record_public_id', $this->stored(EventPublisherDefault::class)->where('plugin_id', $publisher->recordId)->pluck('public_id'))->value('actor_person_id'));
        $listed = $this->callOperation('GET', '/api/v1/eventPublishers', headers: $headers)->assertStatus(200);
        $this->assertSame(['class' => false, 'generalEvent' => true], ApiTestCase::withoutTags($listed->json('items.0.defaults')));
    }

    public function test_a_key_sets_them_and_the_audit_names_the_key(): void
    {
        $publisher = $this->publisher();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);

        $this->set($publisher, ['class' => true, 'generalEvent' => false], KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('defaults.generalEvent', false);

        $entry = DB::table('audit_entries')->whereIn('record_public_id', $this->stored(EventPublisherDefault::class)->where('plugin_id', $publisher->recordId)->pluck('public_id'))->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $made->key->public_id], [$entry->actor_type, $entry->actor_integration_key_id]);
    }

    public function test_a_plugin_that_is_no_place_is_not_found_and_the_operation_is_refused_without_the_permission(): void
    {
        $publisher = $this->publisher();
        $quiet = $this->folders->place(['abilities' => ['carriesChat', 'toSharedPlace'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $quiet = $this->given($quiet, PluginState::InUse);
        [, $headers] = $this->admin();
        [, $viewer] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $reading = $this->readingToken();
        $body = ['class' => true, 'generalEvent' => true];

        $this->set($quiet, $body, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PUT', '/api/v1/eventPublishers/'.$this->unknownId()->value.'/defaults', $body, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->set($publisher, $body, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->set($publisher, $body, $reading)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $this->assertSame(0, $this->stored(EventPublisherDefault::class)->whereIn('plugin_id', [$publisher->recordId, $quiet->recordId])->count());
    }

    public function test_while_the_migration_is_pending_every_place_posts_every_type(): void
    {
        $publisher = $this->publisher();
        $event = $this->event(publish: false);
        [, $headers] = $this->admin();
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE event_publisher_defaults');
            });
            $this->tableAsked();

            $this->callOperation('GET', '/api/v1/eventPublishers', headers: $headers)->assertStatus(200)->assertJsonPath('items.0.defaults', ['class' => true, 'generalEvent' => true]);
            $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $headers)->assertStatus(200)->assertJsonPath('listings.0.posted', true)->assertJsonPath('listings.0.publisher.id', $publisher->id->value);
            $this->assertFalse(Schema::hasTable('event_publisher_defaults'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    public function test_a_default_declares_every_column_and_reference(): void
    {
        $this->assertContains(EventPublisherDefault::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([EventPublisherDefault::class]));
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_publisher_defaults']));
    }

    public function test_the_kept_answers_of_making_publishing_canceling_and_repeating_an_event_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::KEPT_ANSWERS_MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['createEvent', 'publishEvent', 'cancelEvent', 'repeatEvent', 'createBroadcast'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['createBroadcast'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A personal token that reads events only, with the use of its person's roles, of a person with a
     * second factor set up whose role manages events.
     *
     * @return array<string, string> The header that carries the token.
     */
    private function readingToken(): array
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));
        $made = $this->callers->withPersonalToken($person, [TokenScope::EventsRead, TokenScope::RolePowers]);
        $this->give($person, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);

        return $made['headers'];
    }

    /**
     * Set a place's defaults.
     *
     * @param  InstalledPlugin  $plugin  The place.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function set(InstalledPlugin $plugin, array $body, array $headers): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/eventPublishers/'.$plugin->id->value.'/defaults', $body, $headers);
    }

    /**
     * How many audit entries the defaults of a place have.
     *
     * @param  InstalledPlugin  $plugin  The place.
     */
    private function entries(InstalledPlugin $plugin): int
    {
        return DB::table('audit_entries')->whereIn('record_public_id', $this->stored(EventPublisherDefault::class)->where('plugin_id', $plugin->recordId)->pluck('public_id'))->count();
    }

    /**
     * Ask anew whether the table is there: a new guard, and the services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->app->instance(EventPublisherDefaultsTable::class, new EventPublisherDefaultsTable($this->app->make(ConnectionResolverInterface::class)));
    }
}
