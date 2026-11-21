<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Portal\PaymentProblems;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The banner of a payment problem at the top of every portal page (App\Providers\PortalPaymentProblemServiceProvider,
 * App\Services\Portal\PaymentProblems): each open case the server lists for the person, with what it owes,
 * what it is for, the day the membership's grace ends where the case gives one, and Pay now to the Billing
 * page's To pay; a line where there are more; nothing where none is open or the read fails; one call a
 * page, with the open standings; and nothing on the offline page.
 */
final class PaymentProblemBannerTest extends PortalTestCase
{
    /** The address the banner reads the person's cases at. */
    private string $cases;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->cases = '/api/v1/people/'.$this->personId.'/recoveryCases';
    }

    public function test_one_open_case_is_told_with_what_it_owes_and_pay_now_to_the_billing_page(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->cases, 200, A::list([B::recoveryCase('firstCase', ['words' => 'Sample Plan dues', 'owed' => M::money(5000)])]));

        $banner = self::bannerOf($this->get('/portal')->assertOk());

        $this->assertStringContainsString('Your payment of $50.00 for Sample Plan dues is still due.', $banner);
        $this->assertSame(1, substr_count($banner, 'data-testid="paymentProblemPay"'));
        $this->assertStringContainsString('href="'.route('portal.payments').'#toPay" data-testid="paymentProblemPay">Pay now<span class="visually-hidden">, Sample Plan dues</span></a>', $banner);
        $this->assertStringNotContainsString('data-testid="paymentProblemMore"', $banner);
        $this->assertStringNotContainsString('data-testid="paymentProblemGrace"', $banner);
    }

    public function test_the_banner_is_read_once_a_page_with_the_open_standings(): void
    {
        $this->signInAsMember();
        $this->givePaymentsReads();

        $this->get('/portal/payments')->assertOk();

        $calls = $this->api->callsTo('GET', $this->cases);
        $this->assertCount(1, $calls, 'The banner costs a page one call.');
        $this->assertSame(['limit' => (string) PaymentProblems::SHOWN, 'standing' => 'retrying,waitingOnMember,withAdmins'], $calls[0]['query']);
    }

    public function test_two_open_cases_are_each_told_with_their_own_pay_now(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->cases, 200, A::list([
            B::recoveryCase('firstCase', ['words' => 'Sample Plan dues', 'owed' => M::money(5000)]),
            B::recoveryCase('secondCase', ['type' => 'itemTerm', 'words' => 'Sample locker', 'owed' => M::money(1500)]),
        ]));

        $banner = self::bannerOf($this->get('/portal')->assertOk());

        $this->assertMatchesRegularExpression('#Your payment of \$50\.00 for Sample Plan dues is still due\..*Pay now.*Your payment of \$15\.00 for Sample locker is still due\..*Pay now#s', $banner);
        $this->assertSame(2, substr_count($banner, 'data-testid="paymentProblemPay"'));
    }

    public function test_more_cases_than_the_banner_names_end_with_a_line_that_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->cases, 200, A::list([B::recoveryCase('firstCase')], 'nextCases'));

        $banner = self::bannerOf($this->get('/portal')->assertOk());

        $this->assertStringContainsString('<li data-testid="paymentProblemMore">You have more payments due.</li>', $banner);
    }

    public function test_the_day_a_memberships_grace_ends_is_said_as_the_server_gives_it(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->cases, 200, A::list([B::recoveryCase('firstCase', ['graceEndsOn' => '2030-01-22'])]));

        $banner = self::bannerOf($this->get('/portal')->assertOk());

        $this->assertStringContainsString('Your membership stays active through 22 Jan 2030.', $banner);
    }

    public function test_no_open_case_draws_no_banner(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="paymentProblem"', $html);
        $this->assertCount(1, $this->api->callsTo('GET', $this->cases));
    }

    public function test_a_refused_read_draws_the_page_without_the_banner_and_says_nothing_of_it(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->cases, 404, A::refusal('notFound', 'There is no such person.'));

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="paymentProblem"', $html);
        $this->assertStringNotContainsString('There is no such person.', $html);
        $this->assertStringContainsString('data-testid="standing"', $html, 'The page is drawn whole.');
    }

    public function test_an_answer_the_client_cannot_read_draws_the_page_without_the_banner(): void
    {
        $this->signInAsMember();
        $this->api->answerOutsideTheContract('GET', $this->cases, 200, ['items' => 'not a list']);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="paymentProblem"', $html);
        $this->assertStringContainsString('data-testid="standing"', $html, 'The page is drawn whole.');
    }

    public function test_the_offline_page_draws_no_banner_and_reads_no_case(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->cases, 200, A::list([B::recoveryCase('firstCase')]));

        $html = (string) $this->get('/portal/offline')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="paymentProblem"', $html);
        $this->assertSame([], $this->api->callsTo('GET', $this->cases));
    }

    /**
     * The banner, as the page draws it.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    private static function bannerOf(TestResponse $response): string
    {
        $html = (string) $response->getContent();
        if (preg_match('#<div class="alert alert-danger" role="status" data-testid="paymentProblem">.*?</ul>\s*</div>#s', $html, $banner) !== 1) {
            self::fail('The banner is drawn.');
        }

        return $banner[0];
    }
}
