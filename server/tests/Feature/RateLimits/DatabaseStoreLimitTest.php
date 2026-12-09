<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Tests\Support\Api\SampleOperations;

/**
 * The limits counted in the store the server runs on (docs/design.md SEC-7): the test runs count in the
 * array store, and the server in the database store on the guarded connection, where the limiter's
 * writes pass through the write guard and the statement classifier. Here the limiter is given the
 * database store, and an over-limit call is refused end to end with its counter in the `cache` table.
 * Each count is counted and checked in one statement, under the keys Laravel's limiter reads: a call at
 * the number is refused and not counted, a count past its window starts again, and a call refused by a
 * later count takes back the counts made for it.
 */
final class DatabaseStoreLimitTest extends RateLimitsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        SampleOperations::register($this->app);
        config(['cache.default' => 'database', 'cache.limiter' => 'database']);
        $before = $this->app->make(RateLimiter::class);
        $limiter = new RateLimiter($this->app->make('cache')->store('database'));
        foreach (RateLimitClass::cases() as $class) {
            $named = $before->limiter($class->value);
            if ($named !== null) {
                $limiter->for($class->value, $named);
            }
        }
        $this->app->instance(RateLimiter::class, $limiter);
        RateLimiterFacade::clearResolvedInstance(RateLimiter::class);
        $this->app->forgetInstance(SourceLimiter::class);
        $this->app->forgetInstance(FailureLimit::class);
    }

    public function test_over_the_limit_in_the_database_store_is_refused_with_the_time_to_wait(): void
    {
        $this->useStaticSettings()->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 2);
        $address = $this->ownAddress();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $refused = $this->callOperation('GET', '/api/v1/sampleStatus');

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $wait = (int) $refused->headers->get('Retry-After');
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(60, $wait);
        $key = (string) config('cache.prefix').'rateLimit:publicReading:address:'.hash('sha256', $address);
        $this->assertSame(1, DB::table('cache')->where('key', $key)->count());
        $this->assertSame(1, DB::table('cache')->where('key', $key.':timer')->count());
    }

    public function test_a_count_is_counted_in_one_statement_refused_uncounted_at_its_number_and_starts_again_after_its_window(): void
    {
        $this->useStaticSettings()->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 2);
        $address = $this->ownAddress();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $key = 'rateLimit:publicReading:address:'.hash('sha256', $address);
        $stored = (string) config('cache.prefix').$key;
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements, $stored): void {
            if (in_array($stored, $query->bindings, true)) {
                $statements++;
            }
        });
        $limiter = $this->app->make(RateLimiter::class);

        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->assertSame(1, $statements, 'The call is counted, and checked, in one statement.');
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->assertSame(2, $limiter->attempts($key), 'The refused call is not counted.');
        $this->assertTrue($limiter->tooManyAttempts($key, 2));
        $this->assertGreaterThan(0, $limiter->availableIn($key), 'Laravel\'s limiter reads the same count and the same end.');
        $this->travel(61)->seconds();
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->assertSame(1, $limiter->attempts($key), 'A count past its window starts again.');
    }

    public function test_a_call_refused_by_a_later_count_takes_back_the_counts_made_for_it(): void
    {
        $limiter = $this->app->make(SourceLimiter::class);
        $source = $this->ownAddress();
        $target = 'target-'.bin2hex(random_bytes(4));
        $sourceKey = 'rateLimit:signIn:address:'.hash('sha256', $source);
        $laravel = $this->app->make(RateLimiter::class);
        $this->assertNotInstanceOf(RefusalResponse::class, $limiter->limitCounts(RateLimitClass::SignIn, [[CountedBy::Address, $source, 5], [CountedBy::Target, $target, 1]]));
        $this->assertSame(1, $laravel->attempts($sourceKey));

        $refused = $limiter->limitCounts(RateLimitClass::SignIn, [[CountedBy::Address, $source, 5], [CountedBy::Target, $target, 1]]);

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(1, $laravel->attempts($sourceKey), 'The source counted for the refused call is taken back.');
    }
}
