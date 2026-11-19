<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Http\Controllers\Public\Signing\SigningCodes;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response as PageResponse;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The secrets of a code and a link to sign the waiver pass through the frontend's pages (docs/design.md
 * AGR-6, SEC-18, SEC-19, LOG-3): after each outcome (the page, signed, refused, not working) a code's
 * secret is in no address a page goes on to, no page's markup or headers, the session's old input, any
 * key of the session but where the codes are kept, and no entry of the log; a link's secret is kept
 * nowhere at all. Both landings send no referrer.
 */
final class SigningSecretTest extends SigningTestCase
{
    /** The frontend's log. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_a_code_that_is_signed_keeps_its_secret_in_the_codes_place_alone_and_then_nowhere(): void
    {
        $this->scriptRequest('open');
        $this->scriptText();

        $landed = $this->get('/sign?request='.$this->requestId.'&secret='.self::SECRET)->assertStatus(303)->assertHeader('Referrer-Policy', 'no-referrer');
        $page = $this->get('/sign/'.$this->requestId)->assertOk();
        $this->assertKeptNowhere(self::SECRET, $landed, $page);
        $this->assertSame(self::SECRET, session(SigningCodes::SESSION)[$this->requestId]['secret'] ?? null);
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed'));
        $pressed = $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303);
        $signed = $this->get('/sign/'.$this->requestId)->assertOk();

        $this->assertKeptNowhere(self::SECRET, $pressed, $signed);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()), 'Forgotten once signed.');
    }

    public function test_a_refused_press_and_a_code_that_does_not_work_keep_its_secret_nowhere(): void
    {
        $this->scriptRequest('open');
        $this->scriptText();
        $this->get('/sign?request='.$this->requestId.'&secret='.self::SECRET)->assertStatus(303);
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 422, A::refusal('signatureRequestRefused', 'This no longer works. Ask your instructor for a new code.'));

        $pressed = $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303);
        $page = $this->get('/sign/'.$this->requestId)->assertOk();
        $this->api->answer('GET', '/api/v1/signatureRequests/'.$this->requestId, 404, A::refusal('notFound', 'There is no such signature request.'));
        $wrong = $this->get('/sign?request='.$this->requestId.'&secret='.self::SECRET)->assertStatus(303)->assertRedirect('/sign/notWorking');
        $notWorking = $this->get('/sign/notWorking')->assertOk();

        $this->assertKeptNowhere(self::SECRET, $pressed, $page, $wrong, $notWorking);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
    }

    public function test_a_links_secret_is_kept_nowhere(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, $this->exchanged());
        $this->scriptRequest('open');
        $this->scriptText();

        $landed = $this->get('/sign/open?secret='.self::LINK_SECRET)->assertStatus(303)->assertHeader('Referrer-Policy', 'no-referrer');
        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $this->assertKeptNowhere(self::LINK_SECRET, $landed, $page);
        $this->assertStringNotContainsString(self::LINK_SECRET, serialize($this->app['session.store']->all()));
    }

    /**
     * The secret is in no address a page went on to, no page's markup or headers, the session's old
     * input, any key of the session but the codes kept, or the log.
     *
     * @param  string  $secret  The secret.
     * @param  TestResponse<PageResponse>  ...$pages  The answers given.
     */
    private function assertKeptNowhere(string $secret, TestResponse ...$pages): void
    {
        foreach ($pages as $page) {
            $this->assertStringNotContainsString($secret, (string) $page->headers->get('Location'), 'Not in an address gone on to.');
            $this->assertStringNotContainsString($secret, (string) $page->headers, 'Not in a header.');
            $this->assertStringNotContainsString($secret, (string) $page->getContent(), 'Not in a page.');
        }
        $session = $this->app['session.store']->all();
        $this->assertStringNotContainsString($secret, serialize($this->app['session.store']->getOldInput()), 'Not in the old input.');
        Arr::forget($session, SigningCodes::SESSION);
        $this->assertStringNotContainsString($secret, serialize($session), 'Not in the session but where the code is kept.');
        $logged = '';
        foreach ($this->log->entries() as $entry) {
            $logged .= $entry['message']."\n".print_r($entry['context'], true);
        }
        $this->assertStringNotContainsString($secret, $logged, 'Not in the log.');
    }
}
