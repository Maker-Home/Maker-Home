<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PluginState;
use App\Models\SessionListings\SessionPublisherDefault;
use App\Services\Audit\MigrationWindow;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SessionListings\SessionPublisherDefaultsTable;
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
 * Each place's default by type of session (docs/design.md EVT-38, API-22): set whole by whoever manages
 * sessions, a person or an integration key, which the audit records; a repeat writes nothing; a plugin that
 * is no place is not found; the list of places answers each one's; while the migration that adds the
 * table is pending every place posts every type; the record passes the census; and the migration that
 * forgets the kept answers of a session whose answer gained its listings.
 */
final class SessionPublisherDefaultsTest extends SessionListingsTestCase
{
    public function test_a_person_sets_a_places_defaults_once_and_the_list_answers_them(): void
    {
        $publisher = $this->publisher();
        [$admin, $headers] = $this->admin();

        $first = $this->set($publisher, ['class' => false, 'event' => true], $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $entries = $this->entries($publisher);
        $second = $this->set($publisher, ['class' => false, 'event' => true], $headers)->assertStatus(200);

        $this->assertSame(['id' => $publisher->id->value, 'name' => $publisher->name(), 'defaults' => ['class' => false, 'event' => true]], ApiTestCase::withoutTags($first->json()));
        $this->assertSame($first->json(), $second->json());
        $this->assertSame($entries, $this->entries($publisher), 'The repeat writes nothing.');
        $this->assertSame(2, $this->stored(SessionPublisherDefault::class)->where('plugin_id', $publisher->recordId)->count(), 'Both rows are written.');
        $this->assertSame($admin->public_id, DB::table('audit_entries')->where('record_type', 'sessionPublisherDefault')->whereIn('record_public_id', $this->stored(SessionPublisherDefault::class)->where('plugin_id', $publisher->recordId)->pluck('public_id'))->value('actor_person_id'));
        $listed = $this->callOperation('GET', '/api/v1/sessionPublishers', headers: $headers)->assertStatus(200);
        $this->assertSame(['class' => false, 'event' => true], ApiTestCase::withoutTags($listed->json('items.0.defaults')));
    }

    public function test_a_key_sets_them_and_the_audit_names_the_key(): void
    {
        $publisher = $this->publisher();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionPublisherEdit, Permission::EventsSessionPublisherView]);

        $this->set($publisher, ['class' => true, 'event' => false], KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('defaults.event', false);

        $entry = DB::table('audit_entries')->whereIn('record_public_id', $this->stored(SessionPublisherDefault::class)->where('plugin_id', $publisher->recordId)->pluck('public_id'))->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $made->key->public_id], [$entry->actor_type, $entry->actor_integration_key_id]);
    }

    public function test_a_plugin_that_is_no_place_is_not_found_and_the_operation_is_refused_without_the_permission(): void
    {
        $publisher = $this->publisher();
        $quiet = $this->folders->place(['abilities' => ['carriesChat', 'postsToDestinations'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $quiet = $this->given($quiet, PluginState::InUse);
        [, $headers] = $this->admin();
        [, $viewer] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $reading = $this->readingToken();
        $body = ['class' => true, 'event' => true];

        $this->set($quiet, $body, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PUT', '/api/v1/sessionPublishers/'.$this->unknownId()->value.'/defaults', $body, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->set($publisher, $body, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->set($publisher, $body, $reading)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $this->assertSame(0, $this->stored(SessionPublisherDefault::class)->whereIn('plugin_id', [$publisher->recordId, $quiet->recordId])->count());
    }

    public function test_while_the_migration_is_pending_every_place_posts_every_type(): void
    {
        $publisher = $this->publisher();
        $session = $this->event(publish: false);
        [, $headers] = $this->admin();
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE session_publisher_defaults');
            });
            $this->tableAsked();

            $this->callOperation('GET', '/api/v1/sessionPublishers', headers: $headers)->assertStatus(200)->assertJsonPath('items.0.defaults', ['class' => true, 'event' => true]);
            $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $headers)->assertStatus(200)->assertJsonPath('listings.0.posted', true)->assertJsonPath('listings.0.publisher.id', $publisher->id->value);
            $this->assertFalse(Schema::hasTable('session_publisher_defaults'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    public function test_a_default_declares_every_column_and_reference(): void
    {
        $this->assertContains(SessionPublisherDefault::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([SessionPublisherDefault::class]));
        $this->assertSame([], AuditedModelCensus::tableFindings(['session_publisher_defaults']));
    }

    /**
     * A personal token that reads sessions only, with the use of its person's roles, of a person with a
     * second factor set up whose role manages sessions.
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
        $this->grantPermissionsTo($person, [Permission::EventsSessionPublisherEdit, Permission::EventsSessionPublisherView]);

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
        return $this->callOperationFromRead('PUT', '/api/v1/sessionPublishers/'.$plugin->id->value.'/defaults', $body, $headers);
    }

    /**
     * How many audit entries the defaults of a place have.
     *
     * @param  InstalledPlugin  $plugin  The place.
     */
    private function entries(InstalledPlugin $plugin): int
    {
        return DB::table('audit_entries')->whereIn('record_public_id', $this->stored(SessionPublisherDefault::class)->where('plugin_id', $plugin->recordId)->pluck('public_id'))->count();
    }

    /**
     * Ask anew whether the table is there: a new guard, and the services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->swap(SessionPublisherDefaultsTable::class, new SessionPublisherDefaultsTable($this->app->make(ConnectionResolverInterface::class)));
    }
}
