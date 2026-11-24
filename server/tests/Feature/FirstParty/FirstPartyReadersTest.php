<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Support\Api\ApiRouteFiles;
use App\Support\FirstParty\FirstPartyCall;
use Illuminate\Support\Facades\Route;
use Tests\ApiTestCase;
use Tests\Support\FirstParty\FrontendSignIn\ReadersSample;

/**
 * The parts that read what the first-party step keeps on a request find it under the names and in the
 * form the step writes it (docs/design.md API-17, R274): the frontend's address, in canonical form, is the
 * address a passkey is checked for, and the device the frontend stated is the one a sign-in is shown as.
 * A call of the server's own type, with no step before it, finds the server's address.
 */
final class FirstPartyReadersTest extends FirstPartyTestCase
{
    /** The path of the sample operation that answers what the readers found. */
    private const string READERS = '/api/v1/frontendSamples/readers';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Route::prefix('api/v1')->middleware(ApiRouteFiles::middlewareOf('frontendReaders.php'))->group(static function (): void {
            Route::post('/frontendSamples/readers', ReadersSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::PermissionMissing),
            ]);
        });
    }

    public function test_the_readers_find_the_frontends_address_and_device_as_the_step_keeps_them(): void
    {
        $shouted = str_replace('https://frontend', 'HTTPS://FRONTEND', $this->frontend->origin).':443';

        $response = $this->callOperation('POST', self::READERS, headers: $this->frontend->headers(more: [
            FirstPartyCall::ORIGIN_HEADER => $shouted,
            FirstPartyCall::DEVICE_HEADER => 'A tablet the frontend named',
        ]));

        $response->assertStatus(200);
        $this->assertSame([
            'passkeyOrigin' => $this->frontend->origin,
            'device' => 'A tablet the frontend named',
        ], ApiTestCase::withoutTags($response->json()));
        $this->assertNotSame(rtrim((string) config('app.url'), '/'), $this->frontend->origin, 'The frontend\'s address is not the server\'s own.');
    }
}
