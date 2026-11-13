<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\SourceLimiter;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Tests\Support\Api\SampleOperations;

/**
 * The limits counted in the store the server runs on (docs/design.md SEC-7): the test runs count in the
 * array store, and the server in the database store on the guarded connection, where the limiter's
 * writes pass through the write guard and the statement classifier. Here the limiter is given the
 * database store, and an over-limit call is refused end to end with its counter in the `cache` table.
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
        $this->app->forgetInstance(RefusedCredentialLimit::class);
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
}
