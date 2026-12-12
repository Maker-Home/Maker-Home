<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\BegunReauthentication;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\SecurityForms;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\ReauthenticationsHarness;
use Tests\Support\FakeApiTransport;
use Tests\Support\MemoryLogger;
use Tests\Support\ScriptedApiTransport;

/**
 * What the portal's security forms share (App\Services\Portal\SecurityForms): the reauthentication begun for one
 * operation and the person, given only where the form answered it, a reauthentication given replacing the browser's
 * session id as the dialog's does, a refusal of it named by the page's fields, and the way back that puts
 * back only what it is told.
 */
final class SecurityFormsTest extends TestCase
{
    private const string PERSON_ID = 'PersonId00000000000001';

    private const string REAUTHENTICATION_ID = 'ProofId000000000000001';

    private ScriptedApiTransport $api;

    private Store $session;

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApiTransport;
        $this->session = new Store('sample', new ArraySessionHandler(10));
        $this->session->start();
        $this->log = new MemoryLogger;
    }

    public function test_the_reauthentication_is_begun_for_the_operation_and_the_person(): void
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, ['id' => self::REAUTHENTICATION_ID, 'etag' => '"r6c9585590a79e5d96b1b59fed8982388"', 'action' => 'Change your password.', 'records' => [], 'ways' => ['recoveryCode'], 'passwordInUse' => true, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => A::MOMENT]);

        $reauthentication = $this->forms()->begin('changeOwnPassword', self::PERSON_ID);

        $this->assertInstanceOf(BegunReauthentication::class, $reauthentication);
        $this->assertSame(['operationId' => 'changeOwnPassword', 'pathParameters' => ['personId' => self::PERSON_ID]], $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body']);
    }

    public function test_a_form_that_answered_no_way_gives_nothing(): void
    {
        $before = $this->session->getId();

        $this->assertNull($this->forms()->prove(Request::create('/form', 'POST', ['reauthenticationId' => self::REAUTHENTICATION_ID, 'ways' => ['recoveryCode'], 'recoveryCode' => '']), 'changeOwnPassword'));
        $this->assertSame([], $this->api->calls);
        $this->assertSame($before, $this->session->getId(), 'Nothing given, nothing replaced.');
        $this->assertFalse($this->forms()->reauthenticated('changeOwnPassword'));
    }

    public function test_a_reauthentication_given_replaces_the_session_id_destroying_the_entry_under_the_old_one_and_tells_the_next_page(): void
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION_ID.'/answers', 204);
        $this->session->put('signIn.grant', ['kept' => true]);
        $this->session->save();
        $this->session->start();
        $before = $this->session->getId();
        $handler = $this->session->getHandler();
        $this->assertNotSame('', $handler->read($before));

        $refused = $this->forms()->prove(Request::create('/form', 'POST', ['reauthenticationId' => self::REAUTHENTICATION_ID, 'ways' => ['recoveryCode'], 'recoveryCode' => 'abcd-efgh']), 'changeOwnPassword');

        $this->assertNull($refused);
        $this->assertNotSame($before, $this->session->getId(), 'The session id is replaced at the reauthentication.');
        $this->assertSame('', $handler->read($before), 'The entry under the old id is gone from the store.');
        $this->assertStringContainsString('kept', (string) $handler->read($this->session->getId()), 'The new entry is written at once, with what the session held.');
        $this->assertTrue($this->forms()->reauthenticated('changeOwnPassword'));
        $this->assertFalse($this->forms()->reauthenticated('requestOwnSignInAddressChange'));
    }

    public function test_a_refused_answer_is_named_by_the_pages_field_and_its_developers_message_logged(): void
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION_ID.'/answers', 400, A::refusal('invalidArgument', 'That did not work.', ['answer' => 'Wrong code.']));

        $before = $this->session->getId();

        $refused = $this->forms()->prove(Request::create('/form', 'POST', ['reauthenticationId' => self::REAUTHENTICATION_ID, 'ways' => ['recoveryCode'], 'recoveryCode' => 'abcd-efgh']), 'changeOwnPassword');

        $this->assertInstanceOf(ShownRefusal::class, $refused);
        $this->assertSame(['recoveryCode' => 'Wrong code.'], $refused->fields);
        $this->assertTrue($this->log->has('info', 'The API refused a call'));
        $this->assertStringNotContainsString('abcd-efgh', (string) json_encode($this->log->entries()));
        $this->assertSame($before, $this->session->getId(), 'A reauthentication refused replaces nothing.');
    }

    public function test_the_way_back_keeps_the_refusal_and_puts_back_only_what_it_is_told(): void
    {
        $request = Request::create('/form', 'POST', ['address' => 'new@example.org', 'passwordInUse' => 'inUse']);
        $request->setLaravelSession($this->session);

        $back = $this->forms()->back($request, new ShownRefusal('undoPending', 'Not yet.'), 'signInAddress', '/back', ['address']);

        $this->assertSame(303, $back->getStatusCode());
        $this->assertSame('/back', $back->getTargetUrl());
        $this->assertSame(['address' => 'new@example.org'], $this->session->get('_old_input'));
        $this->assertSame('signInAddress', AdminFeedback::formOf($this->session->get(AdminFeedback::REFUSAL)));
        $this->assertStringNotContainsString('inUse', (string) json_encode($this->session->all()));
    }

    public function test_done_says_so_on_the_next_page_and_keeps_what_to_do_next_for_it(): void
    {
        $done = $this->forms()->done('/next', 'Link sent', 'Open the link in this browser.');

        $this->assertSame(303, $done->getStatusCode());
        $this->assertSame('Link sent', $this->session->get(AdminFeedback::DONE));
        $this->assertSame(['words' => 'Open the link in this browser.'], $this->session->get(AdminFeedback::KEPT.'.'.SecurityForms::NEXT));
    }

    /**
     * The forms, on the scripted API and the session.
     */
    private function forms(): SecurityForms
    {
        return new SecurityForms(new ApiClient($this->api), new RefusalsForPeople($this->log), new FormOutcome(new RefusalsForPeople($this->log), ReauthenticationsHarness::reauthentications($this->session, new FakeApiTransport, signedIn: true), new AdminFeedback($this->session)), self::requestIn($this->session), $this->session);
    }

    /**
     * A request in the test's session, as the service is given one.
     *
     * @param  Store  $session  The session.
     */
    private static function requestIn(Store $session): Request
    {
        $request = Request::create('https://frontend.mh.test/form', 'POST');
        $request->setLaravelSession($session);

        return $request;
    }
}
