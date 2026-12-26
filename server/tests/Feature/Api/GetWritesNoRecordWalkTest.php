<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Services\Contract\ContractFiles;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Api\NoFailureLimit;
use App\Support\Audit\Actor;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordWrites;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * While a GET is answered the server writes no table but the working tables (RFC 9110, section 9.2.1; AUD-1):
 * every read of the contract whose path can be filled is read as the sample admin, and each statement it sends
 * is listened to. A reader's read of its own state is held by the unlock tests, since its key must stand at a
 * door kept unlocked.
 *
 * It holds a rule over the whole contract, so it is in the group rules, which `mh test rules` runs for a change
 * that adds an operation, a kit component or a permission, and the nightly runs.
 */
#[Group('rules')]
#[Group('slow')]
final class GetWritesNoRecordWalkTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    /** How many ids of a list's rows fill a parameter of the path after it. */
    private const int IDS_PER_PARAMETER = 2;

    /** @var array<string, mixed> The contract, as committed. */
    private array $contract = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5c::1']);
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        // The walk makes hundreds of reads from one caller, and some are refused it.
        foreach (RateLimitClass::cases() as $class) {
            RateLimiter::for($class->value, static fn (): Limit => Limit::none());
        }
        $this->swap(FailureLimit::class, new NoFailureLimit);
        $this->contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
    }

    public function test_no_get_writes_a_record_table(): void
    {
        $admin = $this->asSystem(fn (): Person => $this->app->make(SampleAdminFixture::class)->sampleAdmin());
        $callers = $this->app->make(CallerFixture::class);
        $headers = $this->asSystem(static fn (): array => $callers->admin($admin))['headers'];
        $writes = new RecordWrites;
        $found = [];
        $read = 0;
        $filled = [];
        $paths = array_keys(is_array($this->contract['paths'] ?? null) ? $this->contract['paths'] : []);
        sort($paths);
        foreach ($paths as $template) {
            if (! is_array($this->contract['paths'][$template]['get'] ?? null)) {
                continue;
            }
            foreach ($this->filled($template, $headers, $filled) as $url) {
                $tables = $writes->of(function () use ($url, $headers, &$read): void {
                    $this->body($url, $headers);
                    $read++;
                });
                if ($tables !== []) {
                    $found[] = "GET {$url}: writes ".implode(', ', $tables);
                }
            }
        }

        $this->assertGreaterThan(100, $read, 'The walk read the contract\'s reads.');
        $this->assertSame([], $found, 'A GET wrote a record table: what it writes is an act of its own, a POST.');
    }

    public function test_the_walk_names_a_record_table_written_and_lets_a_working_table_through(): void
    {
        $writes = new RecordWrites;

        $tables = $writes->of(fn (): Person => $this->asSystem(fn (): Person => $this->app->make(PersonFixture::class)->person()));

        $this->assertContains('people', $tables);
        $this->assertContains('audit_entries', $tables);
        $this->assertSame([], $writes->of(fn (): mixed => $this->app['db']->table('cache')->insert(['key' => 'walk', 'value' => 'x', 'expiration' => 0])), 'A working table is let through.');
        $this->assertNull(RecordWrites::tableWritten('select * from "people"'));
    }

    /**
     * Run something as the system acting at a developer's request.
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

    /**
     * The addresses a path template is read at: itself where it has no parameter, and, for its last
     * parameter, up to two ids or keys from the rows of the list at the path before it.
     *
     * @param  string  $template  The path template.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, list<string>>  $filled  The addresses each template was filled with so far.
     * @return list<string>
     *
     * @param-out array<string, list<string>> $filled
     */
    private function filled(string $template, array $headers, array &$filled): array
    {
        if (isset($filled[$template])) {
            return $filled[$template];
        }
        if (preg_match('#^(.*)/\{([A-Za-z]+)\}(.*)$#', $template, $parts) !== 1) {
            return $filled[$template] = [$template];
        }
        [, $before, $parameter, $after] = $parts;
        if (str_contains($after, '{')) {
            return $filled[$template] = [];
        }
        $urls = [];
        foreach ($this->filled($before, $headers, $filled) as $list) {
            $page = $this->body($list, $headers);
            $items = $page instanceof \stdClass && is_array($page->items ?? null) ? array_slice($page->items, 0, self::IDS_PER_PARAMETER) : [];
            foreach ($items as $row) {
                $value = $row instanceof \stdClass ? ($row->{$parameter} ?? (str_ends_with($parameter, 'Id') ? ($row->id ?? null) : ($row->key ?? null))) : null;
                if (is_string($value)) {
                    $urls[] = $list.'/'.rawurlencode($value).$after;
                }
            }
        }

        return $filled[$template] = $urls;
    }

    /**
     * The body of a read at an address, as the caller: null where it is not a JSON object.
     *
     * @param  string  $url  The address.
     * @param  array<string, string>  $headers  The caller's headers.
     */
    private function body(string $url, array $headers): ?\stdClass
    {
        $response = $this->call('GET', $url, [], [], [], $this->transformHeadersToServerVars($headers));
        if ($response->getStatusCode() !== 200 || ! str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')) {
            return null;
        }
        $body = json_decode((string) $response->getContent(), false);

        return $body instanceof \stdClass ? $body : null;
    }
}
