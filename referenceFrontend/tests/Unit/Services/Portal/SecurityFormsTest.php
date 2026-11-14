<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\BegunFreshProof;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\SecurityForms;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;
use Tests\Support\ScriptedApiTransport;

/**
 * What the portal's security forms share (App\Services\Portal\SecurityForms): the proof begun for one
 * operation and the person, given only where the form answered it, a refusal of it named by the page's
 * fields, and the way back that puts back only what it is told.
 */
final class SecurityFormsTest extends TestCase
{
    private const string PERSON_ID = 'PersonId00000000000001';

    private const string PROOF_ID = 'ProofId000000000000001';

    private ScriptedApiTransport $api;

    private Store $session;

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApiTransport;
        $this->session = new Store('sample', new ArraySessionHandler(10));
        $this->log = new MemoryLogger;
    }

    public function test_the_proof_is_begun_for_the_operation_and_the_person(): void
    {
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, ['id' => self::PROOF_ID, 'action' => 'Change your password.', 'records' => [], 'ways' => ['recoveryCode'], 'passwordInUse' => true, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => A::MOMENT]);

        $proof = $this->forms()->begin('changeOwnPassword', self::PERSON_ID);

        $this->assertInstanceOf(BegunFreshProof::class, $proof);
        $this->assertSame(['operationId' => 'changeOwnPassword', 'pathParameters' => ['personId' => self::PERSON_ID]], $this->api->callsTo('POST', '/api/v1/frontendProofs')[0]['body']);
    }

    public function test_a_form_that_answered_no_way_gives_nothing(): void
    {
        $this->assertNull($this->forms()->prove(Request::create('/form', 'POST', ['freshProofId' => self::PROOF_ID, 'ways' => ['recoveryCode'], 'recoveryCode' => ''])));
        $this->assertSame([], $this->api->calls);
    }

    public function test_a_refused_answer_is_named_by_the_pages_field_and_its_developers_message_logged(): void
    {
        $this->api->answer('POST', '/api/v1/frontendProofs/'.self::PROOF_ID.'/answers', 400, A::refusal('malformed', 'That did not work.', ['answer' => 'Wrong code.']));

        $refused = $this->forms()->prove(Request::create('/form', 'POST', ['freshProofId' => self::PROOF_ID, 'ways' => ['recoveryCode'], 'recoveryCode' => 'abcd-efgh']));

        $this->assertInstanceOf(ShownRefusal::class, $refused);
        $this->assertSame(['recoveryCode' => 'Wrong code.'], $refused->fields);
        $this->assertTrue($this->log->has('info', 'The API refused a call'));
        $this->assertStringNotContainsString('abcd-efgh', (string) json_encode($this->log->entries()));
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

    public function test_done_says_so_on_the_next_page(): void
    {
        $done = $this->forms()->done('/next', 'Done it.');

        $this->assertSame(303, $done->getStatusCode());
        $this->assertSame('Done it.', $this->session->get(AdminFeedback::DONE));
    }

    /**
     * The forms, on the scripted API and the session.
     */
    private function forms(): SecurityForms
    {
        return new SecurityForms(new ApiClient($this->api), new RefusalsForPeople($this->log), new AdminFeedback($this->session));
    }
}
