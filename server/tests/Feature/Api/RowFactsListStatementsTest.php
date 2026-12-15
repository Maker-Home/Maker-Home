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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Database\ClassDatabaseOfItsOwn;
use Tests\Support\Roles\GrantsPermissions;

/**
 * What a page costs of five lists whose rows each name facts kept elsewhere (docs/design.md PAY-3, PAY-11,
 * PAY-13, REP-6, EVT-31, API-5): the charges, the disputes, the cases of money to recover, the schedules of
 * reports and a session's waitlist each read each fact of their rows once for the page, so a larger page
 * costs what a page of two does, within {@see ALLOWANCE}, and gives each row as it is given alone; the
 * cases are those of memberships, so a page of two holds the rows whose standing reads the most. And what
 * a caller who sees the money and the name of only some payers is given of the charges, the disputes and
 * the cases of every payer, though they hold those lists' permissions: nothing, refused as missing the
 * permission, as an admin who sees every payer is given them.
 *
 * Its tests load the sample set, which takes seconds, so they are in the group slow, which the default run
 * leaves out and a landing runs: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RowFactsListStatementsTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;
    use GrantsPermissions;

    /** The most statements a larger page may cost beyond a page of two: a read of the page's related records that a page holding none of them skips. */
    private const int ALLOWANCE = 3;

    /** The schedules the admin makes, which the samples make none of. */
    private const int SCHEDULES = 6;

    /** Whether the samples are loaded and the schedules made. */
    private static bool $loaded = false;

    /** @var ?list<string> Each statement run while counting, by its shape; null while not counting. */
    private ?array $recorded = null;

    public function test_a_larger_page_costs_what_a_page_of_two_does_and_gives_each_row_as_alone(): void
    {
        $admin = $this->loaded();
        $this->listenForStatements();

        $grows = [];
        foreach ($this->lists() as $name => $path) {
            $all = count((array) $this->callOperation('GET', $path.'limit=20', headers: $admin)->assertStatus(200)->json('items'));
            $this->assertGreaterThanOrEqual(3, $all, "The samples hold three rows or more of {$name}.");
            $two = $this->statementsOf($path, 2, $admin);
            $more = $this->statementsOf($path, $all, $admin);
            if (count($more) - count($two) > self::ALLOWANCE) {
                $grows[] = "{$name} costs ".count($two).' statements for two rows and '.count($more)." for {$all}:\n".$this->added($two, $more);
            }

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
        $this->assertSame([], $grows, implode("\n", $grows));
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
     * Record each statement while counting, by its shape: values, numbers and lists of them taken out.
     */
    private function listenForStatements(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($this->recorded !== null) {
                $this->recorded[] = (string) preg_replace(["/'(?:[^']|'')*'/", '/\b\d+\b/', '/\?(?:\s*,\s*\?)+/', '/\s+/'], ["'?'", '?', '?…', ' '], $query->sql);
            }
        });
    }

    /**
     * The statements of one page of a list, called once before it is counted.
     *
     * @param  string  $path  The list, with a query ready for more parameters.
     * @param  int  $limit  The page's size.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string> Each statement's shape.
     */
    private function statementsOf(string $path, int $limit, array $as): array
    {
        $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200)->assertJsonCount($limit, 'items');
        $this->recorded = [];
        $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200);
        $counted = $this->recorded;
        $this->recorded = null;

        return $counted;
    }

    /**
     * The shapes a larger page asked more often than a smaller, each with how many more times.
     *
     * @param  list<string>  $fewer  The smaller page's statements.
     * @param  list<string>  $more  The larger page's statements.
     */
    private function added(array $fewer, array $more): string
    {
        $counts = array_count_values($more);
        foreach ($fewer as $shape) {
            $counts[$shape]--;
        }
        $added = array_filter($counts, static fn (int $count): bool => $count > 0);
        arsort($added);

        return implode("\n", array_map(static fn (string $shape, int $count): string => "+{$count} ".mb_strimwidth($shape, 0, 300, '…'), array_keys($added), $added));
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
