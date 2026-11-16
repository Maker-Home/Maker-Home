<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ReauthenticationsHarness;
use Tests\Support\FakeApiTransport;
use Tests\Support\MemoryLogger;

final class FormOutcomeTest extends TestCase
{
    private Store $session;

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('sample', new ArraySessionHandler(10));
    }

    public function test_a_form_that_needs_a_reauthentication_goes_back_to_its_page_with_the_dialog(): void
    {
        $transport = new FakeApiTransport([[200, ReauthenticationsHarness::token()], [200, ReauthenticationsHarness::begun()]]);

        $answer = $this->outcome($transport)->refused($this->form(), self::reauthenticationNeeded(), 'sampleOperation', 'sampleForm', '/form', ['recordId' => 'R']);

        $this->assertSame('/page?tab=a', $answer->getTargetUrl());
        $this->assertSame(303, $answer->getStatusCode());
        $this->assertSame([['method' => 'GET', 'path' => '/api/v1/tokens/current'], ['method' => 'POST', 'path' => '/api/v1/frontendReauthentications']], $transport->calls);
        $this->assertSame(['operationId' => 'sampleOperation', 'pathParameters' => ['recordId' => 'R']], $transport->sent[1]['body']);
        $dialog = $this->session->get(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->assertSame(['/page', '/form', 'POST'], [$dialog['shownAt'], $dialog['sendTo'], $dialog['method']]);
        $this->assertNull($this->session->get(AdminFeedback::REFUSAL), 'The refusal is not shown beside the form: the dialog asks.');
    }

    public function test_a_form_sent_again_after_a_reauthentication_and_still_asked_for_one_shows_the_refusal_and_asks_none(): void
    {
        $transport = new FakeApiTransport;

        $answer = $this->outcome($transport)->refused($this->form(resumed: true), self::reauthenticationNeeded(), 'sampleOperation', 'sampleForm', '/form', ['recordId' => 'R']);

        $this->assertSame('/form', $answer->getTargetUrl());
        $shown = $this->session->get(AdminFeedback::REFUSAL);
        // A flash is read by the next request; this one reads it where it was put.
        $this->assertIsArray($shown);
        $this->assertSame(['sampleForm', 'reauthenticationNeeded'], [$shown['form'] ?? null, $shown['code'] ?? null]);
        $this->assertSame([], $transport->calls, 'No other reauthentication is begun.');
    }

    /**
     * The service, over a session and an API of the test's own.
     *
     * @param  FakeApiTransport  $transport  The API.
     */
    private function outcome(FakeApiTransport $transport): FormOutcome
    {
        return new FormOutcome(new RefusalsForPeople(new MemoryLogger), ReauthenticationsHarness::reauthentications($this->session, $transport, signedIn: true), new AdminFeedback($this->session));
    }

    /**
     * The form, sent the first time or again after a reauthentication.
     *
     * @param  bool  $resumed  Whether it is sent again after a reauthentication.
     */
    private function form(bool $resumed = false): Request
    {
        $form = Request::create('https://frontend.mh.test/form', 'POST', ['a' => '1']);
        $form->setLaravelSession($this->session);
        $form->attributes->set(Reauthentications::RESUMED, $resumed);

        return $form;
    }

    /**
     * The API's refusal that a reauthentication is needed.
     */
    private static function reauthenticationNeeded(): Refusal
    {
        return Refusal::fromArray(['error' => ['code' => 'reauthenticationNeeded', 'message' => 'Prove it.', 'devMessage' => 'A reauthentication is needed.', 'fields' => []]]);
    }
}
