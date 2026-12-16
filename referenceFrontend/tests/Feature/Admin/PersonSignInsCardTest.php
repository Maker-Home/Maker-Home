<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\IncludeStatus;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Sign-ins and tokens card of a person's page (docs/design.md SEC-21, API-18): where the person is
 * signed in and their personal tokens, each a page at a time, End, Revoke and Sign out everywhere each
 * behind its box and acting in place, the card drawn disabled for a caller who may not end a person's
 * sign-ins or is not shown them, and the admin's own record leading to their own sign-ins. The two
 * recovery confirms point to it, and redraw it.
 */
final class PersonSignInsCardTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string SESSIONS = self::PERSON.'/signInSessions';

    private const string TOKENS = self::PERSON.'/personalTokens';

    public function test_the_card_draws_where_they_are_signed_in_and_their_tokens_with_each_box_and_a_page_at_a_time(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Card Person']));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([A::signInSession('laptop', 'A browser on a laptop'), A::signInSession('phone', 'A browser on a phone')], 'moreSessions'));
        $limited = ['scopes' => ['certificationsRead', 'rolePowers']] + A::personalToken('door', 'Door script');
        $this->api->respond('GET', self::TOKENS, 200, A::list([A::personalToken('script', 'Calendar script'), $limited]));
        $this->api->respond('GET', '/api/v1/people/'.self::ME.'/personalTokenScopes', 200, A::personalTokenScopes());

        $page = $this->get(self::PAGE.'?tokensCursor=secondPage')->assertOk();
        $card = InPlace::part((string) $page->getContent(), ShowPerson::SIGN_INS);

        $this->assertSame('secondPage', $this->api->callsTo('GET', self::TOKENS)[0]['query']['cursor']);
        $page->assertSeeInOrder(['data-testid="signIn"', 'id="personSignIns"'], false);
        $this->assertStringContainsString('<h2 class="card-title" id="signInsTitle">Sign-ins and tokens</h2>', $card);
        foreach (['Where they are signed in', 'A browser on a laptop', 'End this sign-in?', 'A browser on a laptop is signed out at once.', 'A browser on a phone', 'Personal access tokens', 'Their personal access tokens keep working when they are signed out everywhere. Revoke each one by itself.', 'Calendar script', 'Everything they can do', 'Revoke Calendar script?', 'Scripts that use it stop working at once. Card Person is told.', 'Door script', 'Certifications: read, with their admin work.'] as $words) {
            $this->assertStringContainsString($words, $card);
        }
        $this->assertStringContainsString('Sign Card Person out everywhere?', $card);
        $this->assertStringContainsString('They are signed out on every browser and device, and phones set up for their badge stop working. Their personal access tokens keep working: revoke each one below.', $card);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">Sign out everywhere</button>', $card);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">End</button>', $card);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">Revoke</button>', $card);
        $this->assertSame(5, substr_count($card, 'data-mh-target="'.ShowPerson::SIGN_INS.'"'), 'Two End, two Revoke and Sign out everywhere each redraw the card.');
        $this->assertStringContainsString('signInsCursor=moreSessions', $card);
        $this->assertStringContainsString('data-mh-target="'.ShowPerson::PAGED.'"', $card);
        $this->assertStringNotContainsString('data-mh-sign-out', $card, 'Nothing here signs this browser out.');
    }

    public function test_each_empty_table_says_so(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([]));
        $this->api->respond('GET', self::TOKENS, 200, A::list([]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPerson::SIGN_INS);

        $this->assertStringContainsString('Not signed in anywhere.', $card);
        $this->assertStringContainsString('No personal access tokens.', $card);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/personalTokenScopes'), 'No token is limited, so the words are not read.');
    }

    public function test_a_list_the_persons_read_could_not_give_says_so_in_place_of_its_table(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::SESSIONS, 429, A::refusal('overLimit', 'Too many requests. Try again in a minute.'));
        $this->api->respond('GET', self::TOKENS, 200, A::list([A::personalToken('script', 'Calendar script')]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPerson::SIGN_INS);

        $this->assertStringContainsString(IncludeStatus::Failed->sentence(), $card);
        $this->assertStringNotContainsString('Not signed in anywhere.', $card);
        $this->assertStringContainsString('Calendar script', $card);
    }

    public function test_end_revoke_and_sign_out_everywhere_each_send_the_persons_operation_and_redraw_the_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('DELETE', self::SESSIONS.'/'.A::id('phone'), 204);
        $this->api->respond('DELETE', self::TOKENS.'/'.A::id('script'), 204);
        $this->api->respond('DELETE', self::SESSIONS, 204);
        $this->api->respond('GET', self::SESSIONS, 200, A::list([A::signInSession('laptop', 'A browser on a laptop')]));
        $this->api->respond('GET', self::TOKENS, 200, A::list([]));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([A::signInSession('laptop', 'A browser on a laptop')]));
        $this->api->respond('GET', self::TOKENS, 200, A::list([]));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([]));
        $this->api->respond('GET', self::TOKENS, 200, A::list([]));
        $presses = [
            ['/admin/sign-in-sessions/people/'.self::OTHER.'/sign-in-sessions/'.A::id('phone'), 'Session ended'],
            ['/admin/sign-in-sessions/people/'.self::OTHER.'/personal-tokens/'.A::id('script'), 'Token revoked'],
            ['/admin/sign-in-sessions/people/'.self::OTHER, 'They are signed out everywhere.'],
        ];

        $cards = [];
        foreach ($presses as [$url, $done]) {
            $this->call('DELETE', $url, [], [], [], InPlace::pressed(ShowPerson::SIGN_INS, 'http://localhost'.self::PAGE))
                ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);
            $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::SIGN_INS))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-testid="done"', $html);
            $cards[] = InPlace::part($html, ShowPerson::SIGN_INS);
        }

        $this->assertCount(1, $this->api->callsTo('DELETE', self::SESSIONS.'/'.A::id('phone')), 'The session is ended once, by the person\'s id.');
        $this->assertCount(1, $this->api->callsTo('DELETE', self::TOKENS.'/'.A::id('script')), 'The token is revoked once, by the person\'s id.');
        $this->assertCount(1, $this->api->callsTo('DELETE', self::SESSIONS), 'Every session of the person is ended once.');
        $this->assertStringNotContainsString('A browser on a phone', $cards[0]);
        $this->assertStringContainsString('No personal access tokens.', $cards[1]);
        $this->assertStringContainsString('Not signed in anywhere.', $cards[2]);
    }

    public function test_a_refused_press_is_drawn_in_the_card_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('DELETE', self::TOKENS.'/'.A::id('script'), 429, A::refusal('overLimit', 'Too many requests. Try again in a minute.'));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([]));
        $this->api->respond('GET', self::TOKENS, 200, A::list([A::personalToken('script', 'Calendar script')]));

        $this->call('DELETE', '/admin/sign-in-sessions/people/'.self::OTHER.'/personal-tokens/'.A::id('script'), [], [], [], InPlace::pressed(ShowPerson::SIGN_INS, 'http://localhost'.self::PAGE));
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPerson::SIGN_INS))->assertOk()->getContent(), ShowPerson::SIGN_INS);

        $this->assertStringContainsString('Too many requests. Try again in a minute.', $card);
        $this->assertStringContainsString('Calendar script', $card);
    }

    public function test_a_press_answered_not_found_is_drawn_in_the_card_and_changes_nothing(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('DELETE', self::SESSIONS.'/'.A::id('phone'), 404, A::refusal('notFound', 'That sign-in has already ended.'));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([A::signInSession('laptop', 'A browser on a laptop')]));
        $this->api->respond('GET', self::TOKENS, 200, A::list([]));

        $this->call('DELETE', '/admin/sign-in-sessions/people/'.self::OTHER.'/sign-in-sessions/'.A::id('phone'), [], [], [], InPlace::pressed(ShowPerson::SIGN_INS, 'http://localhost'.self::PAGE));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::SIGN_INS))->assertOk()->getContent();
        $card = InPlace::part($html, ShowPerson::SIGN_INS);

        $this->assertStringContainsString('That sign-in has already ended.', $card);
        $this->assertStringContainsString('A browser on a laptop', $card);
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_each_table_says_the_total_its_include_counts(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::SESSIONS, 200, ['totalSize' => 12, 'totalSizeIsMore' => false] + A::list([A::signInSession('laptop', 'A browser on a laptop')], 'moreSessions'));
        $this->api->respond('GET', self::TOKENS, 200, ['totalSize' => 2, 'totalSizeIsMore' => false] + A::list([A::personalToken('script', 'Calendar script')]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPerson::SIGN_INS);

        $this->assertStringContainsString('12 total', $card);
        $this->assertStringContainsString('2 total', $card);
        $this->assertSame([], [...$this->api->callsTo('GET', self::SESSIONS), ...$this->api->callsTo('GET', self::TOKENS)], 'Both come with the person, totals and all.');
    }

    public function test_a_pagers_turn_carries_both_cursors_so_each_list_keeps_its_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([A::signInSession('laptop', 'A browser on a laptop')], 'moreSessions'));
        $this->api->respond('GET', self::TOKENS, 200, A::list([A::personalToken('script', 'Calendar script')], 'moreTokens'));

        $card = InPlace::part((string) $this->get(self::PAGE.'?signInsCursor=thisSessions&tokensCursor=thisTokens')->assertOk()->getContent(), ShowPerson::SIGN_INS);

        $this->assertSame('thisSessions', $this->api->callsTo('GET', self::SESSIONS)[0]['query']['cursor']);
        $this->assertSame('thisTokens', $this->api->callsTo('GET', self::TOKENS)[0]['query']['cursor']);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'?tokensCursor=thisTokens&amp;signInsCursor=moreSessions"', $card, 'Turning the sessions keeps the tokens\' page.');
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'?signInsCursor=thisSessions&amp;tokensCursor=moreTokens"', $card, 'Turning the tokens keeps the sessions\' page.');
    }

    public function test_the_card_is_drawn_disabled_and_reads_nothing_for_a_caller_who_may_not_end_a_persons_sign_ins(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersSecondFactorReset);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $page = $this->get(self::PAGE)->assertOk();
        $card = InPlace::part((string) $page->getContent(), ShowPerson::SIGN_INS);

        $this->assertStringContainsString('Sign-ins and tokens', $card);
        InPlace::assertDisabledIn($card, 'endAllSignIns');
        $this->assertStringNotContainsString('Where they are signed in', $card);
        $this->assertSame([], $this->api->callsTo('GET', self::SESSIONS));
        $this->assertSame([], $this->api->callsTo('GET', self::TOKENS));
    }

    public function test_the_card_is_drawn_disabled_and_reads_nothing_for_a_caller_who_may_end_sign_ins_but_not_see_the_person(): void
    {
        $this->holding(PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPerson::SIGN_INS);

        InPlace::assertDisabledIn($card, 'endAllSignIns');
        $this->assertSame([], $this->api->callsTo('GET', self::SESSIONS));
    }

    public function test_the_card_is_drawn_disabled_with_nothing_of_the_persons_sign_ins_where_the_api_does_not_show_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::SESSIONS, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'members.signInSession.view'));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPerson::SIGN_INS);

        InPlace::assertDisabledIn($card, 'endAllSignIns');
        $this->assertStringNotContainsString('Where they are signed in', $card);
        $this->assertStringNotContainsString('You can&#039;t do that', $card);
        $this->assertSame([], $this->api->callsTo('GET', self::TOKENS));
    }

    public function test_the_card_is_drawn_disabled_and_reads_nothing_where_the_record_does_not_show_the_persons_sign_in(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView, PermissionKey::MembersPersonChangeSignInAddress);
        $notShown = self::person(self::OTHER);
        unset($notShown['signInAddress'], $notShown['secondFactorSetUp']);
        $this->api->respond('GET', self::PERSON, 200, $notShown);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPerson::SIGN_INS);

        InPlace::assertDisabledIn($card, 'endAllSignIns');
        $this->assertSame([], $this->api->callsTo('GET', self::SESSIONS), 'The record does not show the sign-in, so none of it is asked for.');
        $this->assertSame([], $this->api->callsTo('GET', self::TOKENS));
    }

    public function test_on_the_admins_own_record_the_card_leads_to_their_own_sign_ins_and_draws_no_end_revoke_or_sign_out_everywhere(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->respond('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME));
        $this->answerOtherSections(self::ME);

        $card = InPlace::part((string) $this->get('/admin/people/'.self::ME)->assertOk()->getContent(), ShowPerson::SIGN_INS);

        $this->assertStringContainsString('These are your own sign-ins and tokens. <a href="http://localhost/portal/security" data-testid="yourSignIns">Where you are signed in</a>', $card);
        $this->assertStringNotContainsString('endAllSignIns', $card);
        $this->assertStringNotContainsString('Revoke', $card);
        $this->assertStringNotContainsString('>End<', $card);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/signInSessions'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/personalTokens'));
    }

    public function test_both_recovery_confirms_point_to_the_card_only_for_an_admin_who_may_revoke_and_redraw_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersSecondFactorReset, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org']));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $form = $this->get(self::PAGE.'/sign-in-address/new')->assertOk();

        $this->assertStringContainsString('data-testid="tokensKeepWorking">Their personal access tokens keep working.</p>', InPlace::part($html, 'personHead'), 'An admin who may not revoke is not pointed to the card.');
        $form->assertSee('data-testid="tokensKeepWorking">Their personal access tokens keep working.</p>', false);
        $this->assertStringContainsString('data-mh-target="'.ShowPerson::SECOND_FACTOR.'"', InPlace::part($html, 'personHead'), 'Reset second factor redraws the card.');
        $this->assertStringContainsString('data-mh-target="'.ShowPerson::SIGN_IN.'" data-testid="changeSignIn"', InPlace::part($html, 'personSignIn'), 'The change of sign-in email redraws the card.');
    }

    public function test_an_admin_who_may_revoke_is_pointed_to_the_card_on_the_page_and_on_the_forms_own_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersSecondFactorReset, PermissionKey::MembersPersonChangeSignInAddress, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'signInAddress' => 'signs@example.org']));
        $this->api->always('GET', self::SESSIONS, 200, A::list([]));
        $this->api->always('GET', self::TOKENS, 200, A::list([]));
        $sentence = 'data-testid="tokensKeepWorking">Their personal access tokens keep working. Revoke them on the Sign-ins and tokens card if this account may be in the wrong hands.</p>';

        foreach ([self::PAGE, self::PAGE.'/sign-in-address/new'] as $url) {
            $this->get($url)->assertOk()->assertSee($sentence, false);
        }
    }
}
