<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\ApiClient\FrontendSignIn;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\OpenedLink;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\ReauthenticationsHarness;
use Tests\Support\FakeApiTransport;
use Tests\Support\MemoryLogger;

final class LinkPagesTest extends TestCase
{
    private const string OPENING = '0SampleOpening00000000';

    private Store $session;

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('sample', new ArraySessionHandler(10));
        $this->log = new MemoryLogger;
    }

    public function test_an_opened_link_is_kept_read_back_and_forgotten(): void
    {
        $pages = $this->pages();
        $this->assertNull($pages->opened());

        $pages->keep(new OpenedLink('signIn', 'Sample Member', 'member@example.org', null, null, null, self::OPENING));

        $this->assertEquals(new OpenedLink('signIn', 'Sample Member', 'member@example.org', null, null, null, self::OPENING), $pages->opened());
        $pages->forget();
        $this->assertNull($pages->opened());
    }

    public function test_a_kept_value_of_another_shape_is_no_opened_link(): void
    {
        $this->session->put(LinkPages::OPENED, ['name' => 'Sample Member']);

        $this->assertNull($this->pages()->opened());
    }

    public function test_a_step_that_signs_in_forgets_the_link_and_one_that_does_not_keeps_it(): void
    {
        $pages = $this->pages();
        $pages->keep(new OpenedLink('passwordReset', 'Sample Member', null, null, 15, null, self::OPENING));

        $next = $pages->next(FrontendSignIn::fromArray(['state' => 'secondFactorNeeded']));

        $this->assertSame(303, $next->getStatusCode());
        $this->assertSame('/signIn/secondFactor?step=link', $next->getTargetUrl());
        $this->assertNotNull($pages->opened());
        $this->assertSame('/signIn/finish', $pages->next(FrontendSignIn::fromArray(['state' => 'signedIn']))->getTargetUrl());
        $this->assertNull($pages->opened());
    }

    public function test_a_link_that_does_not_work_leads_to_its_page_and_forgets_the_link_without_keeping_a_refusal(): void
    {
        $pages = $this->pages();
        $pages->keep(new OpenedLink('signIn', 'Sample Member', null, null, null, null, self::OPENING));

        $response = $pages->refused(Refusal::fromArray(A::refusal('linkNotWorking', 'This link does not work.')), 'pressSignInLink', '/signIn/emailedLink');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/signIn/linkNotWorking', $response->getTargetUrl());
        $this->assertNull($pages->opened());
        $this->assertNull($this->session->get(AdminFeedback::REFUSAL));
    }

    public function test_any_other_refusal_goes_back_to_its_form_shown_there_and_the_developers_message_goes_to_the_log(): void
    {
        $response = $this->pages()->refused(Refusal::fromArray(A::refusal('overLimit', 'Wait a minute.')), 'requestSignInLink', '/signIn', 'signInLink');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/signIn', $response->getTargetUrl());
        $kept = $this->session->get(AdminFeedback::REFUSAL);
        $this->assertIsArray($kept);
        $this->assertSame(['form' => 'signInLink', 'code' => 'overLimit', 'message' => 'Wait a minute.', 'fields' => []], $kept);
        $this->assertTrue($this->log->has('info', 'The API refused a call'));
    }

    public function test_a_form_of_another_opening_goes_to_the_page_of_the_link_open_now_and_says_nothing_was_done(): void
    {
        $pages = $this->pages();
        $this->assertSame('/signIn/linkNotWorking', $pages->sentForAnotherOpening()->getTargetUrl(), 'With no link open, the link does not work.');
        $this->assertFalse($pages->anotherOpeningWasSent());

        $pages->keep(new OpenedLink('signIn', 'Another Member', null, null, null, null, self::OPENING));
        $toPress = $pages->sentForAnotherOpening();
        $pages->keep(new OpenedLink('passwordReset', 'Another Member', null, null, 15, null, self::OPENING));
        $toReset = $pages->sentForAnotherOpening();

        $this->assertSame([303, '/signIn/emailedLink'], [$toPress->getStatusCode(), $toPress->getTargetUrl()]);
        $this->assertSame([303, '/signIn/newPassword'], [$toReset->getStatusCode(), $toReset->getTargetUrl()]);
        $this->assertTrue($pages->anotherOpeningWasSent());
        $this->assertNotNull($pages->opened(), 'The link open now stays open.');
    }

    public function test_a_landing_refused_or_failed_always_redirects_to_the_page_that_says_the_link_does_not_work(): void
    {
        $pages = $this->pages();
        $pages->keep(new OpenedLink('signIn', 'Sample Member', null, null, null, null, self::OPENING));

        $key = $pages->landingRefused(Refusal::fromArray(A::refusal('permissionMissing', 'This site may not do that.', [], 'system.signIn.pass')));
        $keptKey = $this->session->get(AdminFeedback::REFUSAL);
        $failed = $pages->landingFailed();
        $keptFailure = $this->session->get(AdminFeedback::REFUSAL);
        $notWorking = $pages->landingRefused(Refusal::fromArray(A::refusal('linkNotWorking', 'This link does not work.')));

        foreach ([$key, $failed, $notWorking] as $response) {
            $this->assertSame([303, '/signIn/linkNotWorking'], [$response->getStatusCode(), $response->getTargetUrl()]);
        }
        $this->assertIsArray($keptKey);
        $this->assertSame('permissionMissing', $keptKey['code']);
        $this->assertIsArray($keptFailure);
        $this->assertSame(['unavailable', LinkPages::LANDING_FAILED], [$keptFailure['code'], $keptFailure['message']]);
        $this->assertNull($pages->opened(), 'A link that does not work is forgotten.');
    }

    /**
     * The pages' keeper, on the test's session.
     */
    private function pages(): LinkPages
    {
        return new LinkPages($this->session, new RefusalsForPeople($this->log), new FormOutcome(new RefusalsForPeople($this->log), ReauthenticationsHarness::reauthentications($this->session, new FakeApiTransport, signedIn: true), new AdminFeedback($this->session)), self::requestIn($this->session), $this->createStub(Factory::class));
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
