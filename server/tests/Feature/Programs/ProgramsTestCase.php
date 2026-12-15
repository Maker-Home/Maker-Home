<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Http\Requests\Programs\ChangeProgramRequest;
use App\Http\Requests\Programs\CreateProgramRequest;
use App\Support\System\SystemSettings;
use Database\Fixtures\ProgramFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The base of the programs part's integration and operation tests, on the memberships part's base: a
 * person acting, every setting at its default as values a test can change, with the organization's
 * currency set, real callers and the real permission function over real roles; and the programs fixture.
 */
abstract class ProgramsTestCase extends MembershipsTestCase
{
    /** The organization's currency in these tests. */
    protected const string CURRENCY = 'USD';

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateProgramRequest::class, ChangeProgramRequest::class];

    protected ProgramFixture $programs;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, self::CURRENCY);
        $this->programs = $this->app->make(ProgramFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the programs' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * The headers of a call that makes something, with an idempotency key of its own.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, string>
     */
    protected function making(array $as): array
    {
        return [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value];
    }

    /**
     * An amount as the API takes and gives it, in the organization's currency.
     *
     * @param  int  $amount  The minor units.
     * @return array{amount: int, currency: string}
     */
    protected static function money(int $amount): array
    {
        return ['amount' => $amount, 'currency' => self::CURRENCY];
    }
}
