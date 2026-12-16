<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Services\SignIn\ClientService;
use App\Services\SignInPages\ClientOrigins;
use Illuminate\Support\Str;
use Tests\Feature\SignIn\SignInTestCase;

/**
 * The origins the sign-in pages let a form's post end at (docs/design.md API-17, SEC-18) are made
 * canonical by the one function that makes an origin canonical, the one the first-party step compares
 * a frontend's stated address by: so the pages and the step agree about every return address.
 */
final class ClientOriginsTest extends SignInTestCase
{
    public function test_a_return_address_with_the_schemes_default_port_gives_the_origin_the_first_party_step_compares(): void
    {
        $tail = strtolower(Str::random(10));
        $this->app->make(ClientService::class)->register('Origins '.$tail, ['https://Origins-'.$tail.'.Example.org:443/sign-in/return', 'https://origins-'.$tail.'.example.org:8443/back']);

        $origins = $this->app->make(ClientOrigins::class)->all();

        $this->assertContains('https://origins-'.$tail.'.example.org', $origins);
        $this->assertContains('https://origins-'.$tail.'.example.org:8443', $origins);
        $this->assertNotContains('https://origins-'.$tail.'.example.org:443', $origins, 'A default port is left out, as the step leaves it out.');
    }
}
