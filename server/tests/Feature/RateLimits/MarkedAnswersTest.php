<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\CallerIdentifier;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Middleware\RateLimit;
use App\Support\Api\FailedAnswer;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RateLimits\FailureSamples\FailureSampleRequest;
use Tests\Support\RateLimits\FailureSamples\FailureSamples;
use Tests\Support\RateLimits\FailureSamples\FailureScript;
use Tests\Support\RateLimits\FailureSamples\KeyBesideRefusedToken;
use Tests\Support\StaticSettings;

/**
 * Ordinary answers counted as failures, with the clock stopped (docs/design.md SEC-7, API-10): an
 * operation that declares its rate limit counts marked answers has each answer its code marks counted
 * as a failure of its source, and past the class's number every call from that source is answered
 * `overLimit` with the seconds to the minute's end, before its operation runs. An unmarked answer of it
 * counts nothing. A mark on an operation that does not declare it is a fault, answered `unexpected`,
 * that counts nothing; and a route that is not an operation reads no mark.
 */
final class MarkedAnswersTest extends RateLimitsTestCase
{
    private StaticSettings $settings;

    private FailureScript $script;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->useStaticSettings();
        $this->script = FailureSamples::register($this->app);
        $this->app->instance(CallerIdentifier::class, new KeyBesideRefusedToken($this->callers));
        $this->travelTo(now()->addMinute()->startOfMinute());
        $this->freezeTime();
    }

    public function test_a_marked_answer_of_an_operation_that_declares_it_is_a_failure_and_past_the_number_the_source_is_held(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);

        $this->callSample(FailureSamples::markedPath(RateLimitClass::PublicReading), false)->assertStatus(200);
        $this->assertSame(0, $this->failuresCounted($address), 'An unmarked answer is no failure.');
        $this->callSample(FailureSamples::markedPath(RateLimitClass::PublicReading), true)->assertStatus(200);
        $this->assertSame(1, $this->failuresCounted($address), 'A marked answer is one failure.');
        $this->callSample(FailureSamples::markedPath(RateLimitClass::PublicReading), true)->assertStatus(200);
        $runs = $this->script->runs;
        $this->travel(20)->seconds();

        $held = $this->callSample(FailureSamples::markedPath(RateLimitClass::PublicReading), false);

        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame('40', $held->headers->get('Retry-After'), 'The seconds to the end of the minute of the failures.');
        $this->assertSame($runs, $this->script->runs, 'A held call reaches nothing of the operation.');
        $this->assertSame(2, $this->failuresCounted($address));
    }

    public function test_a_mark_on_an_operation_that_does_not_declare_it_is_answered_unexpected_and_counts_nothing(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1);
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);

        $marked = $this->callSample(FailureSamples::path(RateLimitClass::PublicReading), true);

        $marked->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $this->assertSame(0, $this->failuresCounted($address), 'The failure counted before the call ran is taken back.');
        $this->callSample(FailureSamples::path(RateLimitClass::PublicReading), false)->assertStatus(200);
    }

    public function test_a_route_that_is_not_an_operation_reads_no_mark(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1);
        $path = '/notAnOperation'.bin2hex(random_bytes(4));
        Route::get($path, static function (Request $request): PlainResponse {
            FailedAnswer::mark($request);

            return new PlainResponse('A page.');
        })->middleware([RateLimit::using(RateLimitClass::PublicReading)]);
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);

        $this->get($path)->assertStatus(200);
        $this->get($path)->assertStatus(200);

        $this->assertSame(0, $this->failuresCounted($address));
    }

    /**
     * Call a failure sample that answers with a success, marked as a failure or not.
     *
     * @param  string  $path  The sample's path.
     * @param  bool  $mark  Whether the sample marks its answer.
     * @return TestResponse<Response>
     */
    private function callSample(string $path, bool $mark): TestResponse
    {
        $this->script->answer = null;
        $this->script->mark = $mark;
        $response = $this->postJson($path, ['word' => 'any']);
        $this->app->forgetInstance(FailureSampleRequest::class);

        return $response;
    }

    /**
     * How many failures of the public reading class the limiter holds against an address in this minute,
     * read by the key the limiter keeps them under.
     *
     * @param  string  $address  The address.
     */
    private function failuresCounted(string $address): int
    {
        $key = 'rateLimit:'.RateLimitClass::PublicReading->value.'Failures:address:'.hash('sha256', $address).':'.intdiv(now()->getTimestamp(), 60);

        return (int) $this->app->make(CacheFactory::class)->store(is_string($store = config('cache.limiter')) ? $store : null)->get($key, 0);
    }
}
