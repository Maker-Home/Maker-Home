<?php

declare(strict_types=1);

namespace Tests\Feature\Stage;

use App\Http\Controllers\Stage\ShowClientReturn;
use Tests\TestCase;

final class ShowClientReturnTest extends TestCase
{
    public function test_a_browser_sent_back_to_a_client_on_the_stage_lands_on_a_plain_page_that_keeps_nothing(): void
    {
        $answer = $this->get('/stage/clientReturns/otherClient123/signedIn?code=sampleCode&state=sampleState');
        $this->assertSame(404, $answer->getStatusCode(), 'Only one path segment names the client.');

        $landed = $this->get('/stage/clientReturns/otherClient123?code=sampleCode&state=sampleState');

        $landed->assertOk();
        $this->assertSame(ShowClientReturn::PAGE, $landed->getContent());
        $this->assertStringStartsWith('text/html', (string) $landed->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $landed->headers->get('Cache-Control'));
        $this->assertNull($landed->headers->getCookies()[0] ?? null, 'It sets no cookie.');
    }
}
