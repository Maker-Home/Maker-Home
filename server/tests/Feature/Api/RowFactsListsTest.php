<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSize;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Database\ClassDatabaseOfItsOwn;
use Tests\Support\Roles\GrantsPermissions;

/**
 * Five lists whose rows each name facts kept elsewhere give a row in a page as they give it alone, and are refused
 * whole to a caller who sees only some payers (PAY-3, PAY-11, PAY-13, REP-6, EVT-31, API-5).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RowFactsListsTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;
    use GrantsPermissions;

    /** The schedules the admin makes, which the samples make none of. */
    private const int SCHEDULES = 6;

    /** Whether the samples are loaded and the schedules made. */
    private static bool $loaded = false;

    public function test_a_larger_page_gives_each_row_as_alone(): void
    {
        $admin = $this->loaded();

        foreach ($this->lists() as $name => $path) {
            $all = count((array) $this->callOperation('GET', $path.'limit=20', headers: $admin)->assertStatus(200)->json('items'));
            $this->assertGreaterThanOrEqual(3, $all, "The samples hold three rows or more of {$name}.");
            $whole = (array) $this->callOperation('GET', $path.'limit='.$all, headers: $admin)->json('items');
            $walked = [];
            $next = $path.'limit=1';
            for ($pages = 0; $pages < $all; $pages++) {
                $page = $this->callOperation('GET', $next, headers: $admin)->assertStatus(200);
                $walked = [...$walked, ...(array) $page->json('items')];
                $next = $path.'limit=1&cursor='.urlencode((string) $page->json('nextCursor'));
            }
            $this->assertSame($walked, $whole, "Each row of {$name} is the same in a page of {$all} as alone.");
        }
    }

    public function test_a_caller_who_sees_only_some_payers_is_given_no_list_of_every_payer(): void
    {
        $admin = $this->loaded();
        // The payer of a household sees the money and the name of its adult, and of nobody else, and
        // holds the permissions of the three lists for every record.
        ['payer' => $payer, 'adult' => $adult] = $this->asSystem(fn (): array => $this->app->make(PersonFixture::class)->household());
        $this->asSystem(fn (): mixed => $this->grantPermissions($payer, [Permission::MoneyChargeView, Permission::MoneyDisputeView, Permission::MoneyRecoveryCaseView]));
        $as = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($payer))['headers'];
        $this->callOperation('GET', "/api/v1/people/{$adult->public_id}/payments?limit=2", headers: $as)->assertStatus(200);

        foreach (['charges', 'disputes', 'recoveryCases'] as $name) {
            $this->assertNotSame([], (array) $this->callOperation('GET', "/api/v1/{$name}?limit=2", headers: $admin)->assertStatus(200)->json('items'), "The admin who sees every payer is given {$name}.");
            $refused = $this->callOperation('GET', "/api/v1/{$name}?limit=2", headers: $as)->assertStatus(403);
            $this->assertSame('permissionMissing', $refused->json('error.code'), "A caller who sees only some payers is refused {$name}.");
            $this->assertNull($refused->json('items'), "A caller who sees only some payers is given no row of {$name}.");
        }
    }

    /**
     * The five lists, each by a name of the test's own, with a query ready for more parameters: the
     * waitlist of the session with the most places on it.
     *
     * @return array<string, string>
     */
    private function lists(): array
    {
        $sessionKey = (int) (new SessionWaitlistEntry)->newQuery()->groupBy('session_id')->orderByRaw('count(*) desc')->orderBy('session_id')->value('session_id');
        $session = (new Session)->newQuery()->whereKey($sessionKey)->firstOrFail();

        return [
            'charges' => '/api/v1/charges?',
            'disputes' => '/api/v1/disputes?',
            'recoveryCases' => '/api/v1/recoveryCases?type=membershipTerm&',
            'reportSchedules' => '/api/v1/reportSchedules?',
            'sessionWaitlistEntries' => '/api/v1/sessions/'.$session->public_id.'/waitlistEntries?',
        ];
    }

    /**
     * The samples loaded and the admin's schedules made the first time, and the sample admin signed in.
     *
     * @return array<string, string> The admin's headers.
     */
    private function loaded(): array
    {
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->swap(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        foreach ([PluginRegistry::class, PaymentMethods::class, Charger::class] as $part) {
            $this->app->forgetInstance($part);
        }
        if (! self::$loaded) {
            $keys = $this->app->make(SigningKeys::class);
            if (! $keys->exist()) {
                $keys->make();
            }
            $this->app->make(StoredSettings::class)->refresh();
            $this->asSystem(fn (): array => $this->app->make(SampleSetLoader::class)->load(SampleSize::whole()));
        }
        $admin = $this->asSystem(fn (): Person => $this->app->make(SampleAdminFixture::class)->sampleAdmin());
        $headers = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->admin($admin))['headers'];
        if (! self::$loaded) {
            $role = $this->callOperation('GET', '/api/v1/roles?limit=1', headers: $headers)->json('items.0.id');
            $frequencies = ReportScheduleFrequency::cases();
            for ($made = 0; $made < self::SCHEDULES; $made++) {
                $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => $frequencies[$made % count($frequencies)]->value, 'roleId' => $role], [...$headers, 'Idempotency-Key' => bin2hex(random_bytes(16))])->assertStatus(201);
            }
            // A note on each dispute, so that each row of the page has notes of its own.
            foreach ((array) $this->callOperation('GET', '/api/v1/disputes?limit=20', headers: $headers)->json('items') as $made => $dispute) {
                $this->callOperationFromRead('POST', '/api/v1/disputes/'.$dispute['id'].'/notes', ['words' => "Note {$made} on the dispute."], [...$headers, 'Idempotency-Key' => bin2hex(random_bytes(16))])->assertStatus(201);
            }
            self::$loaded = true;
        }

        return $headers;
    }

    /**
     * Run work as the system, as the samples are made.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
