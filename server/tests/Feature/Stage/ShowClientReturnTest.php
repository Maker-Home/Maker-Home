<?php

declare(strict_types=1);

namespace Tests\Feature\Stage;

use App\Enums\EnvironmentName;
use App\Http\Controllers\Stage\ShowClientReturn;
use App\Support\Database\RuntimeEnvironment;
use Tests\TestCase;

/**
 * A browser sent back to a client on the stage lands on a plain page that keeps nothing, and outside the testing
 * environment the address answers not found.
 */
final class ShowClientReturnTest extends TestCase
{
    public function test_a_browser_sent_back_to_a_client_on_the_stage_lands_on_a_plain_page_that_keeps_nothing(): void
    {
        $response = $this->get('/stage/clientReturns/otherClient123/signedIn?code=sampleCode&state=sampleState');
        $this->assertSame(404, $response->getStatusCode(), 'Only one path segment names the client.');

        $landed = $this->get('/stage/clientReturns/otherClient123?code=sampleCode&state=sampleState');

        $landed->assertOk();
        $this->assertSame(ShowClientReturn::PAGE, $landed->getContent());
        $this->assertStringStartsWith('text/html', (string) $landed->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $landed->headers->get('Cache-Control'));
        $this->assertNull($landed->headers->getCookies()[0] ?? null, 'It sets no cookie.');
    }

    public function test_outside_the_testing_environment_a_stray_registration_answers_not_found(): void
    {
        foreach ([EnvironmentName::Local, EnvironmentName::Production] as $environment) {
            $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment($environment));

            $response = $this->get('/stage/clientReturns/otherClient123?code=sampleCode&state=sampleState');

            $response->assertNotFound()->assertJsonPath('error.code', 'notFound');
            $this->assertStringNotContainsString('Back at the client', (string) $response->getContent(), $environment->value);
        }
    }
}
