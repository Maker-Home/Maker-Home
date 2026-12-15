<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Services\SignInPages\SignInChallenges;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesUrls;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Challenges\ChallengeOn;

/**
 * The challenge on the server's reset page, the second factor's step of a link and the page that sets a
 * new password (docs/design.md SEC-15): while a challenge plugin is on, each draws the check, every form of
 * the step sends its answer, and an answer of the step or a new password sent without a passing answer
 * comes back to its page with what to do, nothing checked or set; with one, it goes on.
 */
final class ChallengeStepPagesTest extends SecondFactorPagesTestCase
{
    use ChallengeOn;

    public function test_the_reset_page_the_links_step_and_the_new_password_page_draw_the_check_and_send_back_a_press_without_its_answer(): void
    {
        $made = $this->withAuthenticator();
        $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($made['person'])]);
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::RESET_LINK, $this->addressOf($made['person']));
        $this->turnChallengeOn();

        $this->browse('GET', SignInPagesUrls::RESET)->assertStatus(200)->assertSee('data-testid="challengeWidget"', false);

        $this->cookie = null;
        $step = $this->landOn($this->browse('GET', $link));
        $this->assertSame(SecondFactorPagesUrls::LINK_STEP, $step['path']);
        $html = (string) $step['page']->getContent();
        $this->assertStringContainsString('data-testid="challengeWidget"', $html);
        $this->assertSame(substr_count($html, 'action="'.SecondFactorPagesUrls::LINK_STEP.'/'), substr_count($html, 'name="challengeAnswer"'), 'Every form of the step sends the answer.');

        $refused = $this->browse('POST', SecondFactorPagesUrls::LINK_STEP.'/code', ['code' => $this->nextCode($made['secret'])]);
        $this->assertSame(SecondFactorPagesUrls::LINK_STEP, $this->pathOf($refused));
        $this->follow($refused)->assertSee(SignInChallenges::NEEDED);

        $passed = $this->browse('POST', SecondFactorPagesUrls::LINK_STEP.'/code', ['code' => $this->nextCode($made['secret']), 'challengeAnswer' => $this->passingChallengeAnswer()]);
        $this->assertSame(SignInPagesUrls::NEW_PASSWORD, $this->pathOf($passed));
        $this->follow($passed)->assertStatus(200)->assertSee('data-testid="challengeWidget"', false);

        $unset = $this->browse('POST', SignInPagesUrls::NEW_PASSWORD, ['password' => 'a long enough new password', 'passwordAgain' => 'a long enough new password']);
        $this->assertSame(SignInPagesUrls::NEW_PASSWORD, $this->pathOf($unset));
        $this->follow($unset)->assertSee(SignInChallenges::NEEDED);
        $this->assertSame([], $this->openSessionsOf($made['person']), 'Nothing is set and nobody is signed in.');
    }

    /**
     * Follow an answer that sends the browser on, as far as the page it lands on.
     *
     * @param  TestResponse<Response>  $response  The first answer.
     * @return array{path: string, page: TestResponse<Response>}
     */
    private function landOn(TestResponse $response): array
    {
        $path = '';
        for ($hops = 0; $hops < 5 && in_array($response->getStatusCode(), [302, 303], true); $hops++) {
            $path = $this->pathOf($response);
            $response = $this->browse('GET', $path);
        }

        return ['path' => $path, 'page' => $response];
    }
}
