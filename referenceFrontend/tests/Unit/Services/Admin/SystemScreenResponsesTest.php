<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\Contracts\ProvenAction;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Admin\SystemScreenResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ReauthenticationsHarness;
use Tests\Support\FakeApiTransport;
use Tests\Support\MemoryLogger;

/**
 * A system screen's action goes on to its page with the sentence, back to its form with the refusal and what was typed,
 * or back with the dialog where a reauthentication is needed, and is done when sent after it.
 */
final class SystemScreenResponsesTest extends TestCase
{
    private Store $session;

    /** @var list<string|ShownRefusal> What the sample action answers, in turn. */
    private array $outcomes = [];

    /** @var list<array<string, mixed>> The data the sample action was given, in turn. */
    private array $performed = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('sample', new ArraySessionHandler(10));
    }

    public function test_an_action_done_goes_on_to_its_page_with_the_sentence(): void
    {
        $this->outcomes = ['It is done.'];

        $response = $this->makeResponses()->carryOut($this->action(), $this->form(), 'sampleOperation', [], ['a' => 1], ['a' => '1'], '/form', '/done');

        $this->assertSame('/done', $response->getTargetUrl());
        $this->assertSame([['a' => 1]], $this->performed);
        $this->assertSame('It is done.', (new AdminFeedback($this->session))->notice());
        $this->assertNull((new AdminFeedback($this->session))->refusal());
    }

    public function test_a_refused_action_goes_back_to_its_form_with_the_refusal_and_what_was_typed(): void
    {
        $this->outcomes = [new ShownRefusal('invalidArgument', 'Check it.', ['a' => 'Not this.'])];

        $response = $this->makeResponses()->carryOut($this->action(), $this->form(), 'sampleOperation', [], ['a' => 1], ['a' => '1'], '/form', '/done');

        $this->assertSame('/form', $response->getTargetUrl());
        $this->assertEquals(new ShownRefusal('invalidArgument', 'Check it.', ['a' => 'Not this.']), (new AdminFeedback($this->session))->refusal());
        $this->assertSame(['a' => '1'], $this->session->get('_flash.new') === null ? null : $this->session->get('_old_input'));
    }

    public function test_an_action_that_needs_a_reauthentication_goes_back_to_its_page_with_the_dialog_and_is_done_when_sent_after_it(): void
    {
        $this->outcomes = [new ShownRefusal('reauthenticationNeeded', 'Prove it.'), 'It is done.'];
        $transport = new FakeApiTransport([[200, ReauthenticationsHarness::token()], [200, ReauthenticationsHarness::begun()]]);

        $response = $this->makeResponses($transport)->carryOut($this->action(), $this->form(), 'sampleOperation', ['recordId' => 'R'], ['a' => 1], [], '/form', '/done');

        $this->assertSame('/page?tab=a', $response->getTargetUrl());
        $this->assertSame('/form', $this->session->get(Reauthentications::DIALOG_KEY.'.sendTo'));
        $waiting = $this->session->get(Reauthentications::SESSION_KEY);
        $this->assertIsArray($waiting);
        $this->assertCount(1, $waiting);
        $this->assertSame('/done', $this->makeResponses()->carryOut($this->action(), $this->form(resumed: true), 'sampleOperation', ['recordId' => 'R'], ['a' => 1], [], '/form', '/done')->getTargetUrl());
        $this->assertSame([['a' => 1], ['a' => 1]], $this->performed);
    }

    public function test_an_action_still_asking_for_a_reauthentication_after_one_was_given_is_refused_and_asks_none(): void
    {
        $this->outcomes = [new ShownRefusal('reauthenticationNeeded', 'Prove it.')];
        $transport = new FakeApiTransport;

        $response = $this->makeResponses($transport)->carryOut($this->action(), $this->form(resumed: true), 'sampleOperation', [], ['a' => 1], [], '/form', '/done');

        $this->assertSame('/form', $response->getTargetUrl());
        $this->assertSame('reauthenticationNeeded', (new AdminFeedback($this->session))->refusal()?->code);
        $this->assertSame([], $transport->calls);
    }

    public function test_a_page_that_asks_for_a_reauthentication_is_drawn_refused_under_the_dialog_and_keeps_its_query_to_be_opened_again(): void
    {
        $transport = new FakeApiTransport([[200, ReauthenticationsHarness::token()], [200, ReauthenticationsHarness::begun()]]);

        $response = $this->makeResponses($transport)->reauthenticationForPage(new ShownRefusal('reauthenticationNeeded', 'Prove it.'), 'listLogEntries', [], Request::create('https://frontend.mh.test/admin/log?level=error'));

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('reauthenticationNeeded', $response->code);
        $this->assertSame(['/admin/log', '/confirm', 'POST'], [$this->session->get(Reauthentications::DIALOG_KEY.'.shownAt'), $this->session->get(Reauthentications::DIALOG_KEY.'.sendTo'), $this->session->get(Reauthentications::DIALOG_KEY.'.method')]);
        $this->assertNotContains(Reauthentications::DIALOG_KEY, $this->session->get('_flash.old', []), 'A page\'s dialog is kept while the page waits, so a reload draws it again.');
        $waiting = $this->session->get(Reauthentications::SESSION_KEY);
        $this->assertIsArray($waiting);
        $kept = array_values($waiting)[0];
        $this->assertIsArray($kept);
        $this->assertSame(['GET', '/admin/log', ['level' => 'error']], [$kept['method'], $kept['path'], $kept['input']]);
        $this->assertSame([], $this->performed);
    }

    /**
     * The service, with the sample action added.
     *
     * @param  ?FakeApiTransport  $transport  The API; one that answers nothing when null.
     */
    private function makeResponses(?FakeApiTransport $transport = null): SystemScreenResponses
    {
        return new SystemScreenResponses(
            $reauthentications = ReauthenticationsHarness::reauthentications($this->session, $transport ?? new FakeApiTransport, signedIn: true),
            new FormOutcome(new RefusalsForPeople(new MemoryLogger), $reauthentications, new AdminFeedback($this->session)),
        );
    }

    /**
     * The form the sample action is sent from.
     *
     * @param  bool  $resumed  Whether it is the form sent again after a reauthentication.
     */
    private function form(bool $resumed = false): Request
    {
        $form = Request::create('https://frontend.mh.test/form', 'POST', ['a' => '1']);
        $form->setLaravelSession($this->session);
        $form->attributes->set(Reauthentications::RESUMED, $resumed);

        return $form;
    }

    /**
     * The sample action: it records its data and answers the next outcome.
     */
    private function action(): ProvenAction
    {
        $test = $this;

        return new class($test) implements ProvenAction
        {
            /**
             * @param  SystemScreenResponsesTest  $test  The test, which keeps what it answers.
             */
            public function __construct(private readonly SystemScreenResponsesTest $test) {}

            /**
             * Record the data and answer the next outcome.
             *
             * @param  array<string, mixed>  $data  The data.
             */
            #[\Override]
            public function perform(array $data): string|ShownRefusal
            {
                return $this->test->performed($data);
            }
        };
    }

    /**
     * Record what the sample action was given and answer its next outcome.
     *
     * @param  array<string, mixed>  $data  The data.
     */
    public function performed(array $data): string|ShownRefusal
    {
        $this->performed[] = $data;

        return array_shift($this->outcomes) ?? throw new \LogicException('The sample action was performed more often than the test said.');
    }
}
