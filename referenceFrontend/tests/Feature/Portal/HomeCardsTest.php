<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Portal\Agreements\SignAgreement;
use App\Http\Controllers\Portal\Home\SendEmailConfirmationLink;
use App\Http\Controllers\Portal\Home\ShowHome;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Portal\AgreementTick;
use App\Support\Portal\PortalSlots;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The cards of the member's home (App\Http\Controllers\Portal\Home\ShowHome): the membership with its
 * plan and the last day paid for, the calendar at the centre with its empty state, what is left to finish
 * with the way to send the confirming link again, what the person owes, their children, and for a person
 * with a role what waits for them. On a phone the badge tile leads, and the
 * membership card is hidden unless it offers to join or to keep the membership. Each card shows what one operation answers, says so plainly when it has
 * nothing, or is not drawn, and tells a refusal in the API's own words.
 */
final class HomeCardsTest extends PortalTestCase
{
    public function test_the_membership_card_tells_the_plan_and_the_last_day_paid_for_in_words(): void
    {
        $membership = ['paidThrough' => '2030-02-15'] + self::membershipAnswer('good', 'Sample monthly');
        $this->signInAsMember(['displayName' => 'Ada Sample'], [$membership]);

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['Your membership', 'Your membership is in good standing.', 'Plan: Sample monthly', 'Paid through 15 February 2030']);
    }

    public function test_a_membership_with_no_last_day_paid_for_says_none(): void
    {
        $membership = ['paidThrough' => null] + self::membershipAnswer('good', 'Sample free plan');
        $this->signInAsMember([], [$membership]);

        $this->get('/portal')->assertOk()->assertSee('Plan: Sample free plan')->assertDontSee('Paid through')->assertDontSee('data-testid="paidThrough"', false);
    }

    public function test_the_calendar_stands_at_the_centre_as_the_server_lists_it_and_says_when_nothing_is_on(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal');

        $response->assertOk()->assertSee('data-testid="calendar"', false)->assertSee('Upcoming')->assertSee('Nothing is on the calendar yet.');
        $response->assertSee('href="http://localhost/portal?view=month"', false);
        $response->assertSee('href="http://localhost/portal?show=mine"', false);
        $calendar = array_filter($this->api->callsTo('GET', '/api/v1/events'), static fn (array $call): bool => ! isset($call['query']['mine']));
        $this->assertCount(1, $calendar, 'The calendar is what the server lists; the card of registrations asks for the person\'s own apart.');
    }

    public function test_a_filter_with_nothing_matching_offers_to_show_everything(): void
    {
        $this->signInAsMember();

        $this->get('/portal?show=classes')->assertOk()->assertSee('No results.')->assertSee('Show everything');
    }

    public function test_on_a_phone_the_membership_and_what_is_left_come_before_the_calendar_and_the_rest_after(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value, PermissionKey::MembersPersonPhotoView->value, PermissionKey::MembersPrivatePhotoView->value]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, [
            'emailConfirmed' => false,
            'guardianOf' => [A::personSummary('child', 'Sample Child')],
            'memberships' => [self::membershipAnswer('good')],
            'balance' => self::balanceAnswer(2500),
        ]));
        $this->api->answer('GET', '/api/v1/queues', 200, A::list([]));
        View::addNamespace('portalTest', __DIR__.'/views');
        $this->app->afterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addCard('portalTest::firstCard', 10);
        });

        $html = (string) $this->get('/portal')->getContent();

        $this->assertMatchesRegularExpression('#data-testid="pageTitle".*data-testid="standing".*data-testid="toFinish".*data-testid="adminCard".*data-testid="calendarEmpty".*data-testid="balance".*data-testid="children".*data-testid="firstCard"#s', $html);
        $this->assertMatchesRegularExpression('#class="mh-calendar__first">.*data-testid="toFinish".*data-testid="adminCard".*</div>\s*<div class="mh-calendar__main" id="calendarLines" data-mh-part >#s', $html);
    }

    public function test_the_badge_tile_stands_first_on_the_page_in_utilities_and_leads_to_the_badge_page(): void
    {
        $this->signInAsMember(['emailConfirmed' => false], [self::membershipAnswer('good')]);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="pageTitle".*<div class="mh-calendar__first">\s*<section class="mh-icon-tiles mh-icon-tiles--phone" aria-labelledby="utilitiesTitle" data-testid="utilitiesCard">.*<a class="mh-icon-tile mh-icon-tile--badge" href="http://localhost/portal/badge" title="Show my membership QR code\. Works with no signal\." data-testid="badgeTile">.*icon-tabler-qrcode.*<span>My QR code</span></a>\s*</div>\s*</section>.*data-testid="standing".*data-testid="toFinish".*</div>\s*<div class="mh-calendar__main" id="calendarLines" data-mh-part >#s', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="badgeTile"'));
    }

    public function test_on_a_phone_the_membership_card_is_hidden_and_stays_in_the_markup_for_the_offline_page(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample'], [self::membershipAnswer('good')]);

        $this->get('/portal')->assertOk()
            ->assertSee('<section class="card mh-card mh-wide-only" aria-labelledby="standingTitle" data-testid="standing"', false)
            ->assertSee('data-mh-keep data-name="Ada Sample"', false)
            ->assertSee('data-testid="standingManage"', false);
    }

    /**
     * The memberships whose card offers what nothing else on the home offers, and the button it offers.
     *
     * @return array<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: string}>
     */
    public static function offers(): array
    {
        return [
            'never a member' => [['standing' => null, 'plan' => null, 'paidThrough' => null], [], 'Become a member'],
            'ended' => [['standing' => 'ended', 'plan' => ['id' => A::id('plan'), 'etag' => '"rbfa94dbf5ba8ed746824c2ba9838fbe0"', 'name' => 'Old plan'], 'paidThrough' => self::day('-40 days')], [], 'Join again'],
            'lapsed' => [[], [self::membershipAnswer('lapsed')], 'Join again'],
            'canceled' => [[], [['endsOn' => self::day('+20 days'), 'canceledAt' => A::MOMENT] + self::membershipAnswer('good')], 'Keep membership'],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields  The person's record, over the sample one.
     * @param  list<array<string, mixed>>  $memberships  Their memberships.
     * @param  string  $offered  The button the card offers.
     */
    #[DataProvider('offers')]
    public function test_on_a_phone_the_membership_card_is_still_shown_while_it_offers_to_join_or_to_keep(array $fields, array $memberships, string $offered): void
    {
        $this->signInAsMember($fields, $memberships);

        $this->get('/portal')->assertOk()
            ->assertSee('<section class="card mh-card" aria-labelledby="standingTitle" data-testid="standing"', false)
            ->assertSee($offered)
            ->assertDontSee('mh-wide-only', false);
    }

    public function test_nothing_left_to_finish_draws_no_card(): void
    {
        $this->signInAsMember(['emailConfirmed' => true, 'secondFactorSetUp' => false]);

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="toFinish"', false)->assertDontSee('To finish');
    }

    public function test_an_address_not_confirmed_is_left_to_finish_with_a_form_that_sends_its_link_again(): void
    {
        $this->signInAsMember(['email' => 'ada@example.org', 'emailConfirmed' => false]);

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSee('To finish')->assertSee('Confirm your address for messages, ada@example.org, with the link sent to it.');
        $this->assertSame(1, preg_match('#data-testid="confirmEmail">.*?<form method="post" action="http://localhost/portal/emailConfirmationLinks" data-mh-target="homeToFinish">.*?name="_token".*?name="idempotencyKey" value="[0-9a-f]{32}".*?Send the link again#s', (string) $response->getContent()));
    }

    public function test_the_link_is_sent_again_and_a_press_after_an_unsure_answer_repeats_the_first_sending(): void
    {
        $this->signInAsMember(['emailConfirmed' => false]);
        $this->api->answer('POST', $this->path('sendEmailConfirmationLink'), 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->answer('POST', $this->path('sendEmailConfirmationLink'), 202);

        $page = $this->get('/portal')->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $found));
        $key = $found[1] ?? '';
        $this->post('/portal/emailConfirmationLinks', ['idempotencyKey' => $key])->assertStatus(303)->assertRedirect('http://localhost/portal');
        $again = $this->get('/portal')->assertOk();
        $this->post('/portal/emailConfirmationLinks', ['idempotencyKey' => $key])
            ->assertRedirect('http://localhost/portal')
            ->assertSessionHas(AdminFeedback::DONE, SendEmailConfirmationLink::DONE);
        $done = $this->get('/portal')->assertOk();

        $again->assertSeeInOrder(['data-testid="confirmEmail"', 'The system cannot answer just now. Try again in a minute.', 'name="idempotencyKey" value="'.$key.'"'], false);
        $done->assertSee(SendEmailConfirmationLink::DONE)->assertDontSee('value="'.$key.'"', false);
        $calls = $this->api->callsTo('POST', $this->path('sendEmailConfirmationLink'));
        $this->assertSame([$key, $key], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'] ?? '', $calls), 'One key, from the sending whose answer did not arrive to the press again.');
    }

    public function test_send_the_link_again_acts_in_place_redrawing_to_finish_and_saying_so(): void
    {
        $this->signInAsMember(['emailConfirmed' => false]);
        $this->api->answer('POST', $this->path('sendEmailConfirmationLink'), 202);

        $this->call('POST', '/portal/emailConfirmationLinks', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowHome::TO_FINISH, url('/portal')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal'));
        $html = (string) $this->get('/portal', InPlace::read(ShowHome::TO_FINISH))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="confirmEmail">.*?Send the link again</button>#s', InPlace::part($html, ShowHome::TO_FINISH));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(SendEmailConfirmationLink::DONE).'</div>', $html);
    }

    public function test_a_refused_link_is_told_in_the_card_in_the_apis_words(): void
    {
        $this->signInAsMember(['emailConfirmed' => false]);
        $this->api->answer('POST', $this->path('sendEmailConfirmationLink'), 429, A::refusal('overLimit', 'You have asked for that link too often today.'));

        $this->post('/portal/emailConfirmationLinks', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('http://localhost/portal');
        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['data-testid="toFinish"', 'data-testid="confirmEmail"', 'You have asked for that link too often today.', 'Send the link again'], false);
        $response->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_sending_the_link_with_nobody_signed_in_goes_to_sign_in_and_asks_nothing(): void
    {
        $this->post('/portal/emailConfirmationLinks', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('http://localhost/signIn?returnTo=%2Fportal');

        $this->assertSame([], $this->api->calls);
    }

    public function test_a_person_with_a_role_and_no_second_factor_is_led_to_set_one_up(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value, PermissionKey::MembersPersonPhotoView->value, PermissionKey::MembersPrivatePhotoView->value]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['secondFactorSetUp' => false]));
        $this->api->answer('GET', '/api/v1/queues', 200, A::list([]));

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['data-testid="setUpSecondFactor"', 'You have a role, and a role works only once you sign in with a second factor.', 'href="http://localhost/portal/security/signIn"', 'Set up a second factor'], false);
    }

    public function test_a_second_factor_is_not_asked_again_of_a_person_who_has_one(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value, PermissionKey::MembersPersonPhotoView->value, PermissionKey::MembersPrivatePhotoView->value]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['secondFactorSetUp' => true]));
        $this->api->answer('GET', '/api/v1/queues', 200, A::list([]));

        $this->get('/portal')->assertOk()->assertSee('data-testid="adminCard"', false)->assertDontSee('data-testid="setUpSecondFactor"', false);
    }

    public function test_a_second_factor_is_not_asked_of_a_member_who_holds_no_role(): void
    {
        $this->signInAsMember(['secondFactorSetUp' => false]);

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="setUpSecondFactor"', false)->assertDontSee('second factor');
    }

    public function test_only_an_agreement_the_person_is_not_current_in_is_left_to_finish(): void
    {
        $this->signInAsMember(self::agreementsIncluded([
            self::agreementAnswer('liabilityWaiverxxxxxxx', 'the liability waiver', true),
            self::agreementAnswer('codeOfConductxxxxxxxxx', 'the code of conduct', false),
        ]));

        $response = $this->get('/portal');

        $response->assertOk()->assertSee('You have not signed the current version of the code of conduct.');
        $response->assertDontSee('the liability waiver');
        $this->assertSame([['include' => 'agreements']], array_column($this->api->callsTo('GET', '/api/v1/people/'.$this->personId), 'query'), 'The record is read once, with the agreements included.');
        $this->assertSame([], $this->api->callsTo('GET', $this->path('agreements')), 'The list of agreements is not called.');
    }

    public function test_each_agreement_left_to_sign_leads_to_its_signing_page_which_comes_back_home(): void
    {
        $this->signInAsMember(self::agreementsIncluded([
            [...self::agreementAnswer('liabilityWaiverxxxxxxx', 'the liability waiver', false), 'currentVersionNumber' => 4],
            self::agreementAnswer('codeOfConductxxxxxxxxx', 'the code of conduct', false),
        ]));

        $response = $this->get('/portal');

        $response->assertOk()->assertSeeInOrder([
            'You have not signed the current version of the liability waiver.', 'href="http://localhost/portal/agreements/liabilityWaiverxxxxxxx/versions/4?from=home"', 'Sign now',
            'You have not signed the current version of the code of conduct.', 'href="http://localhost/portal/agreements/codeOfConductxxxxxxxxx/versions/', '?from=home"', 'Sign now',
        ], false);
    }

    public function test_sign_now_opens_the_signing_page_in_the_modal_and_signing_closes_it_into_to_finish_redrawn(): void
    {
        $this->signInAsMember(self::agreementsIncluded([self::agreementAnswer('codeOfConductxxxxxxxxx', 'the code of conduct', false)]));
        $home = (string) $this->get('/portal')->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="agreementDueSign"', InPlace::part($home, ShowHome::TO_FINISH));
        $this->assertStringContainsString('?from=home" data-mh-modal data-mh-target="'.ShowHome::TO_FINISH.'" data-testid="agreementDueSign">Sign now</a>', $home);
        $page = '/portal/agreements/codeOfConductxxxxxxxxx/versions/1';
        $this->api->answer('POST', $this->path('agreementSignatures'), 201, ['id' => A::id('signature'), 'etag' => '"r6febe8b3312a3b2d2368116792301914"', 'personId' => $this->personId, 'documentId' => 'codeOfConductxxxxxxxxx', 'versionNumber' => 1, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true]);

        $this->call('POST', $page.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'from' => 'home'], [], [], InPlace::fromModal(url('/portal')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal'));
        $this->drawAfresh();
        $this->signInAsMember(self::agreementsIncluded([self::agreementAnswer('codeOfConductxxxxxxxxx', 'the code of conduct', true)]));
        $html = (string) $this->get('/portal', InPlace::read(ShowHome::TO_FINISH))->assertOk()->getContent();

        $this->assertSame('', trim(strip_tags(InPlace::part($html, ShowHome::TO_FINISH))), 'Nothing is left to finish, and the part is drawn empty.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(SignAgreement::DONE).'</div>', $html);
    }

    public function test_a_member_who_holds_only_what_their_standing_gives_is_told_of_no_role_and_shown_no_switch(): void
    {
        $this->signInAsMember(['secondFactorSetUp' => false], [self::membershipAnswer('good')], [PermissionKey::MembersReferralCodeMineEdit->value]);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertStringNotContainsString('You hold a role', $html);
        $this->assertStringNotContainsString('data-testid="areaSwitch', $html);
        $this->assertStringNotContainsString('data-testid="adminCard"', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/queues'), 'Nothing of the admin side is asked for.');
    }

    public function test_a_person_who_holds_a_role_beside_what_their_standing_gives_is_told_of_it_and_shown_the_switch(): void
    {
        $this->signInAsMember(['secondFactorSetUp' => false], [self::membershipAnswer('good')], [PermissionKey::MembersPersonIdentify->value, PermissionKey::MembersPersonListView->value, PermissionKey::MembersReferralCodeMineEdit->value]);
        $this->api->answer('GET', '/api/v1/queues', 200, A::list([]));

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertStringContainsString('You have a role, and a role works only once you sign in with a second factor.', $html);
        $this->assertStringContainsString('data-testid="areaSwitch"', $html);
        $this->assertStringContainsString('data-testid="areaSwitchInMenu"', $html);
    }

    public function test_agreements_offered_and_not_given_are_told_in_the_card(): void
    {
        $this->signInAsMember(self::agreementsNotGiven());

        $response = $this->get('/portal');

        $response->assertOk()->assertSeeInOrder(['data-testid="toFinish"', 'The member system gave a response this page cannot read. Try again in a minute.'], false);
        $response->assertSee('Your membership');
        $this->assertSame([], $this->api->callsTo('GET', $this->path('agreements')));
    }

    public function test_a_balance_with_nothing_in_it_draws_no_card(): void
    {
        $this->signInAsMember();

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="balance"', false)->assertDontSee('What you owe');
        $this->assertSame([], $this->api->callsTo('GET', $this->path('balance')), 'The balance comes with the person\'s own record.');
        $this->assertSame([], $this->api->callsTo('GET', $this->path('memberships')), 'So do the memberships not ended.');
    }

    public function test_what_the_person_owes_is_told_with_what_is_overdue_and_in_credit(): void
    {
        $this->signInAsMember(['balance' => self::balanceAnswer(4500, 2000, 0)]);

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['What you owe', 'You owe', '$45.00', 'Of that, overdue', '$20.00', 'In credit', '$0.00']);
    }

    public function test_credit_alone_draws_the_card(): void
    {
        $this->signInAsMember(['balance' => self::balanceAnswer(0, 0, 1250)]);

        $this->get('/portal')->assertOk()->assertSee('data-testid="balance"', false)->assertSee('$12.50');
    }

    public function test_a_guardian_sees_each_child_leading_to_the_childs_page(): void
    {
        $this->signInAsMember(['guardianOf' => [A::personSummary('firstChild', 'Sample First Child'), A::personSummary('secondChild', 'Sample Second Child')]]);

        $response = $this->get('/portal');

        $response->assertOk()->assertSeeInOrder(['Your children', 'Sample First Child', 'Sample Second Child']);
        $response->assertSee('href="http://localhost/portal/profile/children/'.A::id('firstChild').'"', false);
        $response->assertSee('href="http://localhost/portal/profile/children/'.A::id('secondChild').'"', false);
    }

    public function test_a_person_with_no_children_sees_no_childrens_card(): void
    {
        $this->signInAsMember();

        $this->get('/portal')->assertOk()->assertDontSee('Your children');
    }

    public function test_a_member_with_no_role_sees_nothing_of_the_admin_pages_and_no_queue_is_asked_for(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal');

        $response->assertOk()->assertDontSee('data-testid="adminCard"', false)->assertDontSee('http://localhost/admin', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/queues'));
    }

    public function test_a_person_with_a_role_sees_the_admin_card_counting_the_queues_that_hold_something(): void
    {
        $this->signInWithRole([
            ['key' => 'guardianMissing', 'etag' => '"r677561726469616e4d697373696e6771"', 'count' => 2, 'oldestSince' => null],
            ['key' => 'unreachable', 'etag' => '"r756e726561636861626c657175657565"', 'count' => 0, 'oldestSince' => null],
            ['key' => 'goneQuiet', 'etag' => '"r676f6e65517569657471756575655375"', 'count' => 9, 'oldestSince' => null],
            ['key' => 'systemFaults', 'etag' => '"r73797374656d4661756c747371756575"', 'count' => 2, 'oldestSince' => null],
            ['key' => 'securityEvents', 'etag' => '"r73656375726974794576656e74737175"', 'count' => 1, 'oldestSince' => null],
        ]);

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['data-testid="adminCard"', 'Admin', 'href="http://localhost/admin"', 'data-testid="adminNeeds"', '4 things need attention'], false);
        $response->assertDontSee('http://localhost/admin/queues/', false);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/queues')[0]['query']['limit'] ?? null);
    }

    public function test_one_queue_that_holds_something_is_one_thing(): void
    {
        $this->signInWithRole([['key' => 'guardianMissing', 'etag' => '"r677561726469616e4d697373696e6771"', 'count' => 5, 'oldestSince' => null], ['key' => 'goneQuiet', 'etag' => '"r676f6e65517569657471756575655375"', 'count' => 0, 'oldestSince' => null]]);

        $this->get('/portal')->assertOk()->assertSee('1 thing needs attention');
    }

    public function test_a_person_with_a_role_and_nothing_in_their_queues_is_told_nothing_needs_attention(): void
    {
        $this->signInWithRole([['key' => 'guardianMissing', 'etag' => '"r677561726469616e4d697373696e6771"', 'count' => 0, 'oldestSince' => null]]);

        $this->get('/portal')->assertOk()->assertSeeInOrder(['data-testid="adminCard"', 'Nothing needs attention'], false);
    }

    public function test_a_person_whose_roles_give_no_queue_is_told_nothing_needs_attention(): void
    {
        $this->signInWithRole([]);
        $this->api->answer('GET', '/api/v1/queues', 403, A::refusal('permissionMissing', 'You may not do that.', [], PermissionKey::SystemQueueItemMineView->value));

        $this->get('/portal')->assertOk()->assertSeeInOrder(['data-testid="adminCard"', 'Nothing needs attention'], false)->assertDontSee('You may not do that.');
    }

    public function test_any_other_refusal_of_the_queues_is_told_in_the_card_in_the_apis_words(): void
    {
        $this->signInWithRole([]);
        $this->api->answer('GET', '/api/v1/queues', 429, A::refusal('overLimit', 'Too many requests just now. Wait a minute.'));

        $this->get('/portal')->assertOk()->assertSeeInOrder(['data-testid="adminCard"', 'Too many requests just now. Wait a minute.'], false)->assertDontSee('Nothing needs attention');
    }

    public function test_a_queue_this_frontend_does_not_know_is_counted(): void
    {
        $this->signInWithRole([]);
        $this->api->answerWithAValueAdded('GET', '/api/v1/queues', 200, A::list([['key' => 'someNewQueue', 'etag' => '"r646a610aa8c49789a0fed43ecfe731ba"', 'count' => 4, 'oldestSince' => null]]));

        $this->get('/portal')->assertOk()->assertSee('1 thing needs attention');
    }

    public function test_a_refused_record_reads_nothing_else_of_the_person(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value, PermissionKey::MembersPersonPhotoView->value, PermissionKey::MembersPrivatePhotoView->value]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 503, A::refusal('unavailable', 'The member system is busy. Try again soon.'));

        $this->get('/portal')->assertStatus(200)->assertSee('The member system is busy. Try again soon.');

        $this->assertSame([], $this->api->callsTo('GET', $this->path('balance')));
        $this->assertSame([], $this->api->callsTo('GET', $this->path('agreements')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/queues'));
    }

    /**
     * An operation's path under the signed-in person.
     *
     * @param  string  $under  What of the person: `balance`, `agreements`.
     */
    private function path(string $under): string
    {
        return '/api/v1/people/'.$this->personId.'/'.$under;
    }

    /**
     * Sign in a person who holds a role, with no membership, whose queues the API lists as given.
     *
     * @param  list<array{key: string, count: int}>  $queues  The queues, in the catalogue's order.
     */
    private function signInWithRole(array $queues): void
    {
        $this->signInHolding([PermissionKey::SystemQueueItemMineView->value]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['secondFactorSetUp' => true]));
        if ($queues !== []) {
            $this->api->answer('GET', '/api/v1/queues', 200, A::list($queues));
        }
    }

    /**
     * An agreement as `listPersonAgreements` answers it, never signed.
     *
     * @param  string  $key  Its key.
     * @param  string  $name  Its name.
     * @param  bool  $current  Whether the person is current in it.
     * @return array<string, mixed>
     */
    private static function agreementAnswer(string $key, string $name, bool $current): array
    {
        return ['etag' => '"r3b448abb5751fa9bc23af81edfe89c49"', 'personId' => A::id('signedIn'), 'documentId' => $key, 'title' => $name, 'currentVersionNumber' => 1, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => []];
    }
}
