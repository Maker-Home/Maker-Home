<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ReauthenticationsHarness;
use Tests\Support\FakeApiTransport;
use Tests\Support\MemoryLogger;

/**
 * How a form's outcome goes back to its page: with the dialog where a reauthentication is needed, with the refusal and
 * what was typed where the frontend refuses, and with what was saved where a later call refused.
 */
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

        $response = $this->outcome($transport)->refused($this->form(), self::reauthenticationNeeded(), 'sampleOperation', 'sampleForm', '/form', ['recordId' => 'R']);

        $this->assertSame('/page?tab=a', $response->getTargetUrl());
        $this->assertSame(303, $response->getStatusCode());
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

        $response = $this->outcome($transport)->refused($this->form(resumed: true), self::reauthenticationNeeded(), 'sampleOperation', 'sampleForm', '/form', ['recordId' => 'R']);

        $this->assertSame('/form', $response->getTargetUrl());
        $shown = $this->session->get(AdminFeedback::REFUSAL);
        // A flash is read by the next request; this one reads it in the request that put it.
        $this->assertIsArray($shown);
        $this->assertSame(['sampleForm', 'reauthenticationNeeded'], [$shown['form'] ?? null, $shown['code'] ?? null]);
        $this->assertSame([], $transport->calls, 'No other reauthentication is begun.');
    }

    public function test_a_result_in_view_goes_back_to_its_page_with_no_notice_and_puts_back_only_what_it_is_given(): void
    {
        $press = Request::create('https://frontend.mh.test/sessions/E', 'POST', ['who' => ['P'], 'code' => 'SPRING', '_token' => 'secret']);
        $press->setLaravelSession($this->session);

        $response = $this->outcome(new FakeApiTransport)->shown($press, '/sessions/E', 'eventYours', ['who' => ['P']]);

        $this->assertSame(['/sessions/E', 303], [$response->getTargetUrl(), $response->getStatusCode()]);
        $this->assertNull($this->session->get(AdminFeedback::DONE), 'The part drawn again is the whole answer: no notice.');
        $this->assertNull($this->session->get(AdminFeedback::REFUSAL));
        $this->assertSame(['who' => ['P']], $this->session->get('_old_input'), 'Only what the press puts back is kept for the page.');
    }

    public function test_a_refusal_the_frontend_makes_goes_back_beside_its_form_with_what_was_typed_and_its_key(): void
    {
        $form = Request::create('https://frontend.mh.test/form', 'POST', ['name' => 'Typed', IdempotencyKeys::FIELD => 'key-1', '_token' => 'secret']);
        $form->setLaravelSession($this->session);

        $response = $this->outcome(new FakeApiTransport)->refusedShown($form, new ShownRefusal('invalidArgument', 'Give it a name.', ['name' => 'Too long.']), 'sampleForm', '/form');

        $this->assertSame(['/form', 303], [$response->getTargetUrl(), $response->getStatusCode()]);
        $this->assertSame(['form' => 'sampleForm', 'code' => 'invalidArgument', 'message' => 'Give it a name.', 'fields' => ['name' => 'Too long.']], $this->session->get(AdminFeedback::REFUSAL));
        $this->assertSame(['name' => 'Typed', IdempotencyKeys::FIELD => 'key-1'], $this->session->get('_old_input'), 'What was typed goes back with its idempotency key, so a press sent again is the same press.');
        $this->assertNull($this->session->get(AdminFeedback::DONE));
    }

    public function test_a_refusal_the_frontend_makes_puts_back_only_what_it_is_given(): void
    {
        $form = Request::create('https://frontend.mh.test/form', 'POST', ['password' => 'hunter2', 'email' => 'a@b.test']);
        $form->setLaravelSession($this->session);

        $this->outcome(new FakeApiTransport)->refusedShown($form, new ShownRefusal('invalidArgument', 'Try again.'), null, '/form', ['email' => 'a@b.test']);
        $this->assertSame(['email' => 'a@b.test'], $this->session->get('_old_input'), 'A secret is never put back.');
        $this->assertArrayNotHasKey('form', (array) $this->session->get(AdminFeedback::REFUSAL), 'A refusal that names no form is the page\'s notice.');

        $this->session->flush();
        $this->outcome(new FakeApiTransport)->refusedShown($form, new ShownRefusal('invalidArgument', 'Try again.'), null, '/form', []);
        $this->assertNull($this->session->get('_old_input'));
    }

    /**
     * @return array<string, array{0: bool, 1: ?array<string, string>}>
     */
    public static function partlyDoneTyped(): array
    {
        return [
            'what was typed is kept, the tag read afresh' => [true, ['name' => 'Typed', IdempotencyKeys::FIELD => 'key-1']],
            'drawn from the record as it now stands' => [false, null],
        ];
    }

    /**
     * @param  ?array<string, string>  $kept  What goes back as typed.
     */
    #[DataProvider('partlyDoneTyped')]
    public function test_a_save_refused_after_an_earlier_call_saved_says_what_was_saved(bool $keepTyped, ?array $kept): void
    {
        $form = Request::create('https://frontend.mh.test/form', 'POST', ['name' => 'Typed', RecordTags::FIELD => 'W/"1"', IdempotencyKeys::FIELD => 'key-1']);
        $form->setLaravelSession($this->session);
        $feedback = new AdminFeedback($this->session);

        $response = $this->outcome(new FakeApiTransport)->partlyDone($form, new ShownRefusal('invalidArgument', 'Give it a name.', ['name' => 'Too long.']), 'sampleForm', '/form', 'Some changes were saved. Save again to send the rest.', $keepTyped);

        $this->assertSame(['/form', 303], [$response->getTargetUrl(), $response->getStatusCode()]);
        $this->assertSame('sampleForm', AdminFeedback::formOf((array) $this->session->get(AdminFeedback::REFUSAL)));
        $this->assertSame(['saved' => 'Some changes were saved. Save again to send the rest.'], $feedback->kept(FormOutcome::PARTLY_DONE));
        $this->assertSame($kept, $this->session->get('_old_input'), 'The version tag is never put back: the form reads it as the record now stands.');
        $this->assertNull($this->session->get(AdminFeedback::DONE), 'A save refused part way is never said to be done.');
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
