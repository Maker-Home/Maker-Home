<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\ApiClient\FrontendSignIn;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\OpenedLink;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

final class LinkPagesTest extends TestCase
{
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

        $pages->keep(new OpenedLink('signIn', 'Sample Member', 'member@example.org', null, null, null));

        $this->assertEquals(new OpenedLink('signIn', 'Sample Member', 'member@example.org', null, null, null), $pages->opened());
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
        $pages->keep(new OpenedLink('passwordReset', 'Sample Member', null, null, 15, null));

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
        $pages->keep(new OpenedLink('signIn', 'Sample Member', null, null, null, null));

        $answer = $pages->refused(Refusal::fromArray(A::refusal('linkNotWorking', 'This link does not work.')), 'pressSignInLink', '/signIn/emailedLink');

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame(303, $answer->getStatusCode());
        $this->assertSame('/signIn/linkNotWorking', $answer->getTargetUrl());
        $this->assertNull($pages->opened());
        $this->assertNull($this->session->get(AdminFeedback::REFUSAL));
    }

    public function test_any_other_refusal_goes_back_to_its_form_shown_there_and_the_developers_message_goes_to_the_log(): void
    {
        $answer = $this->pages()->refused(Refusal::fromArray(A::refusal('overLimit', 'Wait a minute.')), 'requestSignInLink', '/signIn', 'signInLink');

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame('/signIn', $answer->getTargetUrl());
        $kept = $this->session->get(AdminFeedback::REFUSAL);
        $this->assertIsArray($kept);
        $this->assertSame(['form' => 'signInLink', 'code' => 'overLimit', 'message' => 'Wait a minute.', 'fields' => []], $kept);
        $this->assertTrue($this->log->has('info', 'The API refused a call'));
    }

    /**
     * The pages' keeper, on the test's session.
     */
    private function pages(): LinkPages
    {
        return new LinkPages($this->session, new RefusalsForPeople($this->log), new AdminFeedback($this->session), $this->createStub(Factory::class));
    }
}
