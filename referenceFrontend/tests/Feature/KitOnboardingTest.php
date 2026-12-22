<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Support\Kit\NoPermission;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * Onboarding's list of steps in the kit (resources/views/features/onboarding/onboarding.blade.php and
 * onboarding/step.blade.php): the count, each mark with its word, the one button in each of its states, a
 * row with no button and a refusal; and its page in the kit (/components/onboarding).
 */
final class KitOnboardingTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private ScriptedApi $api;

    public function test_the_card_says_how_many_steps_are_done_in_a_live_region_above_the_steps(): void
    {
        $html = (string) $this->blade('<x-feature::onboarding.onboarding id="onboarding" :done="2" :of="5"><x-feature::onboarding.onboarding.step id="stepOne" mark="done" title="Agreements" /></x-feature::onboarding.onboarding>');

        $this->assertSeeInOrderIn($html, [
            '<section class="card mh-card mh-onboarding" aria-labelledby="onboarding"',
            'data-testid="onboarding"',
            '<h2 class="card-title" id="onboarding">Onboarding</h2>',
            '<p class="mh-onboarding__count" id="onboardingCount" role="status" data-testid="onboardingCount">2 of 5 done</p>',
            '<ul class="list-group list-group-flush">',
            'id="stepOne"',
            '</ul>',
        ]);
    }

    public function test_each_mark_has_its_own_icon_and_its_word_read_before_the_steps_name(): void
    {
        $done = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepDone" :mark="\App\Enums\OnboardingMark::Done" title="Agreements" line="Signed at 9:58, on their phone" />');
        $toDo = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepToDo" :mark="\App\Enums\OnboardingMark::ToDo" title="ID and legal name" />');

        $this->assertSeeInOrderIn($done, [
            '<span class="mh-onboarding__mark mh-onboarding__mark--done" data-testid="onboardingStepMark">',
            'icon-tabler-circle-check',
            '<span class="visually-hidden">Done: </span>',
            '<span class="mh-onboarding__name">Agreements</span>',
            '<span class="mh-onboarding__line" data-testid="onboardingStepLine">Signed at 9:58, on their phone</span>',
        ]);
        $this->assertSeeInOrderIn($toDo, [
            '<span class="mh-onboarding__mark" data-testid="onboardingStepMark">',
            'icon-tabler-circle"',
            '<span class="visually-hidden">To do: </span>',
            '<span class="mh-onboarding__name">ID and legal name</span>',
        ]);
    }

    public function test_a_working_button_is_a_link_to_the_steps_form(): void
    {
        $html = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepId" mark="toDo" title="ID and legal name" line="Not checked yet." action="Check ID" href="/portal/onboarding/aPerson/identity" />');

        $this->assertStringContainsString('<div class="mh-onboarding__action">', $html);
        $this->assertStringContainsString('<a class="btn btn-primary" href="/portal/onboarding/aPerson/identity" data-testid="onboardingStepAction">Check ID</a>', $html);
        $this->assertStringNotContainsString('disabled', $html);
    }

    public function test_a_button_the_person_lacks_the_permission_for_is_drawn_disabled_with_the_kits_sentence(): void
    {
        $html = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepPhoto" mark="done" title="Private photo" action="Replace" href="/portal/onboarding/aPerson/photo" :permitted="false" />');

        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled title="'.NoPermission::WORDS.'" data-testid="onboardingStepAction">Replace<span class="visually-hidden">, '.NoPermission::WORDS.'</span></button>', $html);
        $this->assertStringNotContainsString('href="/portal/onboarding/aPerson/photo"', $html, 'It cannot be followed.');
    }

    public function test_a_button_that_waits_on_another_step_is_drawn_disabled_with_its_words(): void
    {
        $html = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepOrientation" mark="toDo" title="Orientation" action="Grant" href="/portal/onboarding/aPerson/orientation" waits-on="Check the ID first." />');

        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled title="Check the ID first." data-testid="onboardingStepAction">Grant<span class="visually-hidden">, Check the ID first.</span></button>', $html);
        $this->assertStringNotContainsString('href="/portal/onboarding/aPerson/orientation"', $html, 'It cannot be followed.');
        $this->assertStringNotContainsString(NoPermission::WORDS, $html);
    }

    public function test_more_holds_the_steps_other_acts_as_links_each_disabled_without_its_permission(): void
    {
        $html = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepAgreements" mark="toDo" title="Agreements" action="Show code to sign" href="/code" target="onboardingSteps" :more="$more" />',
            ['more' => [['words' => 'Email the link', 'href' => '/email', 'permitted' => true], ['words' => 'Record paper signature', 'href' => '/paper', 'permitted' => false]]]);

        $this->assertSeeInOrderIn($html, [
            '<a class="btn btn-primary" href="/code" data-mh-modal data-mh-target="onboardingSteps" data-testid="onboardingStepAction">Show code to sign</a>',
            '<details class="dropdown mh-dropdown mh-dropdown--end" data-testid="onboardingStepMore">',
            '<summary class="btn btn-outline-primary mh-onboarding__more-toggle"><span aria-hidden="true">&hellip;</span><span class="visually-hidden">More</span></summary>',
            '<a class="dropdown-item" href="/email" data-mh-modal data-mh-target="onboardingSteps" data-testid="onboardingStepMore1">Email the link</a>',
            '<button type="button" class="dropdown-item mh-dropdown__off" disabled title="'.NoPermission::WORDS.'" data-testid="onboardingStepMore2">Record paper signature<span class="visually-hidden">,</span> <span class="mh-dropdown__words">'.NoPermission::WORDS.'</span></button>',
        ]);
        $this->assertStringNotContainsString('href="/paper"', $html);
        $this->get('/components/onboarding')->assertOk()->assertSee('data-testid="sampleStepSigningMore"', false);
    }

    public function test_a_row_without_an_action_has_no_button(): void
    {
        $html = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepAgreements" mark="done" title="Agreements" line="Signed at 9:58, on their phone" />');

        $this->assertStringNotContainsString('mh-onboarding__action', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('<button', $html);
    }

    public function test_a_refusal_is_the_servers_words_under_the_line_with_its_icon_and_its_word(): void
    {
        $html = (string) $this->blade('<x-feature::onboarding.onboarding.step id="stepCard" mark="toDo" title="Access card" line="No card yet" action="Assign card" href="/portal/onboarding/aPerson/card" :refusal="$words" />', ['words' => 'This person <b> gets no card.']);

        $this->assertSeeInOrderIn($html, [
            'data-testid="onboardingStepLine">No card yet</span>',
            '<p class="mh-onboarding__refusal" data-testid="onboardingStepRefusal">',
            'icon-tabler-alert-circle',
            '<span class="visually-hidden">Error: </span>This person &lt;b&gt; gets no card.</span></p>',
            '</div>',
            'Assign card</a>',
        ]);
    }

    public function test_the_kit_page_draws_the_card_with_its_five_rows_and_the_step_with_more_and_calls_nothing(): void
    {
        $response = $this->get('/components/onboarding')->assertOk();
        $html = (string) $response->getContent();
        $form = route('kit.modal', [], false);

        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        $this->assertStringContainsString('<body class="mh-portal mh-area-member" data-mh-layout="', $html);
        $this->assertSame(6, substr_count($html, 'class="list-group-item mh-onboarding__step"'), 'Five rows, and the step with More.');
        $this->assertSeeInOrderIn($html, [
            'data-testid="sampleOnboardingCount">2 of 5 done</p>',
            'data-testid="sampleStepAgreements"', 'Done: ', 'Agreements', 'Signed at 9:58, on their phone',
            'data-testid="sampleStepIdentity"', 'To do: ', 'ID and legal name', 'Not checked yet.', '<a class="btn btn-primary" href="'.$form.'" data-testid="sampleStepIdentityAction">Check ID</a>',
            'data-testid="sampleStepPhoto"', 'Done: ', 'Private photo', 'Photo taken at 10:03 by Sample Staff', 'disabled title="'.NoPermission::WORDS.'" data-testid="sampleStepPhotoAction">Replace',
            'data-testid="sampleStepCard"', 'To do: ', 'Access card', 'This person is a child on a plan who has never signed in, so they get no card.', 'data-testid="sampleStepCardAction">Assign card</a>',
            'data-testid="sampleStepOrientation"', 'To do: ', 'Orientation', 'disabled title="Check the ID first." data-testid="sampleStepOrientationAction">Grant',
        ]);
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'The page calls nothing.');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"r6e0a99cc2e2b69e1f7c5c06a1b249d72"', 'name' => 'Sample organization', 'timeZone' => 'America/Chicago', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }

    /**
     * Assert that the markup holds each text, in order, as it is written.
     *
     * @param  string  $html  The page or part.
     * @param  list<string>  $texts  The texts, in the order they must stand.
     */
    private function assertSeeInOrderIn(string $html, array $texts): void
    {
        $from = 0;
        foreach ($texts as $text) {
            $at = strpos($html, $text, $from);
            $this->assertNotFalse($at, 'The markup holds "'.$text.'" after what came before it.');
            $from = $at + strlen($text);
        }
    }
}
