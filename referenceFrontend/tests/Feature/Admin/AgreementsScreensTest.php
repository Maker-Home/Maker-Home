<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\AnswerModal;
use App\Support\Admin\IdempotencyKeys;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The agreement pages (docs/design.md AGR-1 to AGR-3, W-18), with the client faked: the Agreements page
 * with each agreement's version, how long a signature counts and whether it holds memberships; the form
 * that makes one with its first text, asking whether signatures expire with "no" chosen; the form that
 * changes one; publishing a new version, which asks whether everyone must sign again and by which day,
 * and the same question, and changes the agreement only where the answer changed; the idempotency key
 * each of the two forms that make a record draws and sends, drawn again after a sending whose outcome is
 * not known; a version shown whole,
 * with the day by which everyone must sign it where it has one; and the menu entry and each change, which a role
 * without the permission is shown disabled.
 */
final class AgreementsScreensTest extends AdminScreenTestCase
{
    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function test_the_list_names_each_agreements_version_lifetime_and_hold_and_offers_what_a_manager_may_do(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([
            self::agreement('liabilityWaiver', 'Liability waiver', 3),
            self::agreement('memberAgreement', 'Member agreement', 1, lifetime: 365, holdsFrom: substr(A::MOMENT, 0, 10)),
        ]));

        $page = $this->get('/admin/agreements');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Agreements');
        $page->assertSeeInOrder(['Name', 'Version', 'A signature counts', 'Holds memberships']);
        $page->assertSeeInOrder(['Liability waiver', 'Version 3', 'Since', 'Never expires', 'No', 'Edit', 'Publish a new version']);
        $page->assertSeeInOrder(['Member agreement', 'Version 1', 'For 365 days', 'From']);
        $page->assertSee('href="http://localhost/admin/agreements/liabilityWaiver/versions/3"', false);
        $page->assertSee('href="http://localhost/admin/agreements/new" data-mh-modal', false);
        $page->assertSee('/assets/formFits.js', false);
    }

    public function test_a_person_who_may_not_manage_is_shown_the_entry_and_each_change_disabled(): void
    {
        $this->signInHolding(['members.person.list']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 1)]));

        $page = $this->get('/admin/agreements');

        self::assertMenuDisables($page, 'Agreements');
        $page->assertSee('Liability waiver');
        foreach (['addAgreement', 'changeAgreement', 'publishVersion'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertDontSee('href="http://localhost/admin/agreements/new"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/agreements', [], function (): void {
            $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 1)]));
        });
    }

    public function test_a_refused_list_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));

        $this->get('/admin/agreements')->assertSee('The member system is not answering. Try again in a minute.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_adding_an_agreement_asks_whether_signatures_expire_with_no_chosen_and_sends_none_for_no(): void
    {
        $this->signInHolding(['members.agreement.manage']);

        $form = $this->get('/admin/agreements/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Add an agreement', 'Name', 'Key', 'Text', 'Hold a membership until this is signed', 'Do signatures expire?', 'No, a signature never expires', 'Yes, after a number of days', 'Days a signature counts', 'Publish it']);
        $form->assertSee('name="signaturesExpire" value="no" checked', false)->assertDontSee('value="yes" checked', false);
        $this->api->answer('POST', '/api/v1/agreements', 201, self::agreement('liabilityWaiver', 'Liability waiver', 1));
        $this->post('/admin/agreements', ['name' => 'Liability waiver', 'key' => 'liabilityWaiver', 'text' => "First line.\nSecond line.", 'signaturesExpire' => 'no', 'signatureLifetimeDays' => '30'])
            ->assertRedirect('/admin/agreements');

        $this->assertSame(['key' => 'liabilityWaiver', 'name' => 'Liability waiver', 'text' => "First line.\nSecond line.", 'holdsMemberships' => false, 'signatureLifetimeDays' => null], $this->api->callsTo('POST', '/api/v1/agreements')[0]['body']);
        $this->assertSame('Liability waiver is published. People sign it from now on.', session('admin.done'));
    }

    public function test_an_agreement_whose_signatures_expire_sends_its_days_and_a_yes_without_days_is_not_sent(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('POST', '/api/v1/agreements', 201, self::agreement('memberAgreement', 'Member agreement', 1, lifetime: 365));

        $this->post('/admin/agreements', ['name' => 'Member agreement', 'key' => 'memberAgreement', 'text' => 'Text.', 'holdsMemberships' => '1', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '365']);
        $this->assertSame(['key' => 'memberAgreement', 'name' => 'Member agreement', 'text' => 'Text.', 'holdsMemberships' => true, 'signatureLifetimeDays' => 365], $this->api->callsTo('POST', '/api/v1/agreements')[0]['body']);

        $this->assertBackWithRefusal($this->post('/admin/agreements', ['name' => 'Other', 'key' => 'other', 'text' => 'Text.', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '']), '/admin/agreements/new',
            'Say how many days a signature counts, or choose that signatures do not expire.', 'agreement-signatureLifetimeDays');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/agreements'), 'A yes without days is not sent.');
    }

    public function test_a_refused_agreement_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('POST', '/api/v1/agreements', 409, A::refusal('agreementKeyTaken', 'An agreement with this key exists. Choose another key.', ['key' => 'Taken.']));

        $this->assertBackWithRefusal($this->post('/admin/agreements', ['name' => 'Waiver', 'key' => 'liabilityWaiver', 'text' => 'Text.', 'signaturesExpire' => 'no']), '/admin/agreements/new',
            'An agreement with this key exists. Choose another key.', 'agreement-key');
    }

    public function test_changing_an_agreement_starts_from_what_it_says_and_sends_the_three_fields(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('memberAgreement', 'Member agreement', 2, lifetime: 365, holdsFrom: substr(A::MOMENT, 0, 10))]));

        $form = $this->get('/admin/agreements/memberAgreement/change');

        self::assertAdminPage($form);
        $form->assertSee('Edit Member agreement')->assertSee('value="Member agreement"', false)->assertSee('value="yes" checked', false)->assertSee('value="365"', false);
        $form->assertSee('name="holdsMemberships" value="1" checked', false)->assertDontSee('name="key"', false)->assertDontSee('name="text"', false);
        $this->api->answer('PATCH', '/api/v1/agreements/memberAgreement', 200, self::agreement('memberAgreement', 'Member agreement', 2));
        $this->patch('/admin/agreements/memberAgreement', ['name' => 'Member agreement', 'signaturesExpire' => 'no'])->assertRedirect('/admin/agreements');

        $this->assertSame(['name' => 'Member agreement', 'holdsMemberships' => false, 'signatureLifetimeDays' => null], $this->api->callsTo('PATCH', '/api/v1/agreements/memberAgreement')[0]['body']);
        $this->get('/admin/agreements/nothingHere/change')->assertNotFound();
    }

    public function test_publishing_a_version_starts_from_the_current_text_with_no_chosen_and_changes_nothing_else_where_the_answer_stands(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, 'The text people sign now.', true));

        $form = $this->get('/admin/agreements/liabilityWaiver/versions/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Publish a new version of Liability waiver', 'It takes effect immediately, and people sign it from then on.', 'Text', 'The text people sign now.', 'Do signatures expire?', 'Publish version 3']);
        $form->assertSee('name="signaturesExpire" value="no" checked', false);
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 201, self::version('liabilityWaiver', 3, 'New words.', true));
        $this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signAgainBy' => '2030-02-01', 'signaturesExpire' => 'no'])->assertRedirect('/admin/agreements');

        $this->assertSame(['text' => 'New words.'], $this->api->callsTo('POST', '/api/v1/agreements/liabilityWaiver/versions')[0]['body']);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/agreements/liabilityWaiver'), 'The answer stands, so the agreement is not changed.');
        $this->assertSame('Version 3 of Liability waiver is published. Everyone who signed an earlier version stays current.', session('admin.done'));
    }

    public function test_the_publish_form_asks_whether_everyone_signs_again_unticked_with_a_day_from_tomorrow_in_the_organizations_time(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T03:00:00Z'));
        $this->signInHolding(['members.agreement.manage'], 'America/New_York');
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, 'Now.', true));

        $form = $this->get('/admin/agreements/liabilityWaiver/versions/new');

        $form->assertSeeInOrder(['Text', 'Require everyone to sign again', 'Leave it unticked for a correction that only matters from now on.', 'By', 'From this day a signature of an earlier version no longer counts.', 'Do signatures expire?']);
        $this->assertMatchesRegularExpression('/name="signAgain" value="yes"\s+aria-describedby/', (string) $form->getContent(), 'The tick starts unticked.');
        $form->assertSee('data-mh-shown-when="signAgain:yes"', false);
        $form->assertSee('name="signAgainBy" value="" min="2030-01-15"', false);
    }

    public function test_publishing_ticked_with_a_day_sends_it_and_says_by_when_everyone_must_sign(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 201, [...self::version('liabilityWaiver', 3, 'New words.', true), 'signAgainBy' => '2030-02-01']);

        $this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '2030-02-01', 'signaturesExpire' => 'no'])->assertRedirect('/admin/agreements');

        $this->assertSame(['text' => 'New words.', 'signAgainBy' => '2030-02-01'], $this->api->callsTo('POST', '/api/v1/agreements/liabilityWaiver/versions')[0]['body']);
        $this->assertSame('Version 3 of Liability waiver is published. Everyone who signed an earlier version must sign it by 1 Feb 2030.', session('admin.done'));
    }

    public function test_publishing_ticked_with_no_day_sends_nothing_and_asks_for_the_day(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, 'Now.', true));

        $this->assertBackWithRefusal($this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '', 'signaturesExpire' => 'no']),
            '/admin/agreements/liabilityWaiver/versions/new', 'Choose the day by which everyone must sign again.', 'agreementVersion-signAgainBy');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/agreements/liabilityWaiver/versions'));
    }

    public function test_a_refused_day_is_drawn_at_its_field_with_the_tick_and_the_day_put_back(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, 'Now.', true));
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 400, A::refusal('malformed', 'Check the day to sign again by.', ['signAgainBy' => 'Choose a day after today, so that people have time to sign.']));

        $this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '2030-01-15', 'signaturesExpire' => 'no'])
            ->assertRedirect('/admin/agreements/liabilityWaiver/versions/new');

        $form = $this->get('/admin/agreements/liabilityWaiver/versions/new');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="agreementVersion-signAgainBy"/', (string) $form->getContent());
        $form->assertSee('Check the day to sign again by.')
            ->assertSee('name="signAgain" value="yes" checked', false)
            ->assertSee('name="signAgainBy" value="2030-01-15"', false)
            ->assertSee('Choose a day after today, so that people have time to sign.');
    }

    public function test_publishing_with_a_new_answer_changes_how_long_a_signature_counts_after_the_version(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 201, self::version('liabilityWaiver', 3, 'New words.', true));
        $this->api->answer('PATCH', '/api/v1/agreements/liabilityWaiver', 200, self::agreement('liabilityWaiver', 'Liability waiver', 3, lifetime: 730));

        $this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '730'])->assertRedirect('/admin/agreements');

        $this->assertSame(['signatureLifetimeDays' => 730], $this->api->callsTo('PATCH', '/api/v1/agreements/liabilityWaiver')[0]['body']);
        $this->assertSame('Version 3 of Liability waiver is published. Everyone who signed an earlier version stays current. A signature now counts for 730 days.', session('admin.done'));
    }

    public function test_a_refused_change_after_publishing_says_the_version_is_published_and_the_expiry_was_not_changed(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 201, self::version('liabilityWaiver', 3, 'New words.', true));
        $this->api->answer('PATCH', '/api/v1/agreements/liabilityWaiver', 400, A::refusal('malformed', 'A signature counts for at most 36525 days.', ['signatureLifetimeDays' => 'Too many.']));

        $this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '99999'])->assertRedirect('/admin/agreements');
        $page = $this->get('/admin/agreements');

        $page->assertSee('Version 3 of Liability waiver is published. Everyone who signed an earlier version stays current. Whether signatures expire was not changed: A signature counts for at most 36525 days.');
        $page->assertDontSee('data-testid="refusal"', false);
    }

    public function test_a_refused_version_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, 'Now.', true));
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 400, A::refusal('malformed', 'Give the text of the new version.', ['text' => 'Give some text.']));

        $this->assertBackWithRefusal($this->post('/admin/agreements/liabilityWaiver/versions', ['text' => ' ', 'signaturesExpire' => 'no']), '/admin/agreements/liabilityWaiver/versions/new', 'Give the text of the new version.', 'agreementVersion-text');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/agreements/liabilityWaiver'));
    }

    public function test_the_form_that_adds_an_agreement_draws_a_key_sends_it_and_draws_it_again_after_an_unsure_answer(): void
    {
        $this->signInHolding(['members.agreement.manage']);

        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', (string) $this->get('/admin/agreements/new')->getContent());
        $this->api->answer('POST', '/api/v1/agreements', 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));
        $this->post('/admin/agreements', ['name' => 'Liability waiver', 'key' => 'liabilityWaiver', 'text' => 'Text.', 'signaturesExpire' => 'no', IdempotencyKeys::FIELD => self::KEY])->assertRedirect('/admin/agreements/new');

        $this->assertSame(self::KEY, $this->api->callsTo('POST', '/api/v1/agreements')[0]['headers']['Idempotency-Key']);
        $this->get('/admin/agreements/new')->assertSee('value="'.self::KEY.'"', false)->assertSee('The member system is busy. Try again in a moment.');
    }

    public function test_the_form_that_publishes_a_version_draws_a_key_sends_it_and_draws_it_again_after_an_unsure_answer(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, 'Now.', true));

        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', (string) $this->get('/admin/agreements/liabilityWaiver/versions/new')->getContent());
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));
        $this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signaturesExpire' => 'no', IdempotencyKeys::FIELD => self::KEY])->assertRedirect('/admin/agreements/liabilityWaiver/versions/new');

        $this->assertSame(self::KEY, $this->api->callsTo('POST', '/api/v1/agreements/liabilityWaiver/versions')[0]['headers']['Idempotency-Key']);
        $this->get('/admin/agreements/liabilityWaiver/versions/new')->assertSee('value="'.self::KEY.'"', false)->assertSee('The member system is busy. Try again in a moment.');
    }

    public function test_a_version_is_shown_whole_one_paragraph_a_line_with_the_way_to_the_others(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 3)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, "First paragraph.\n\nSecond <b>paragraph</b>.", false));

        $page = $this->get('/admin/agreements/liabilityWaiver/versions/2');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Liability waiver, version 2', 'Took effect', 'An earlier version: people sign version 3 now.']);
        $page->assertSee('First paragraph.</p>', false)->assertSee('Second &lt;b&gt;paragraph&lt;/b&gt;.', false);
        $page->assertSee('href="http://localhost/admin/agreements/liabilityWaiver/versions/1"', false)->assertSee('href="http://localhost/admin/agreements/liabilityWaiver/versions/3"', false);
        $this->get('/admin/agreements/nothingHere/versions/1')->assertNotFound();
    }

    public function test_a_version_that_asks_everyone_to_sign_again_says_by_when_above_its_text(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 3)]));
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/3', 200, [...self::version('liabilityWaiver', 3, 'New words.', true), 'signAgainBy' => '2030-02-01']);
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/2', 200, self::version('liabilityWaiver', 2, 'Old words.', false));

        $this->get('/admin/agreements/liabilityWaiver/versions/3')->assertOk()
            ->assertSeeInOrder(['Everyone who signed an earlier version must sign this one by 1 Feb 2030.', 'New words.']);
        $this->get('/admin/agreements/liabilityWaiver/versions/2')->assertOk()->assertDontSee('must sign this one by');
    }

    public function test_an_agreement_on_a_later_page_of_the_list_is_found(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 1)], 'nextPage'));
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('minorWaiver', 'Minor waiver', 1)]));

        $this->get('/admin/agreements/minorWaiver/change')->assertOk()->assertSee('Edit Minor waiver');

        $calls = $this->api->callsTo('GET', '/api/v1/agreements');
        $this->assertCount(2, $calls);
        $this->assertSame('nextPage', $calls[1]['query']['cursor'] ?? null);
    }

    public function test_an_agreement_changed_in_the_modal_comes_back_to_the_list_as_it_was_and_redraws_it_in_place(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $list = url('/admin/agreements').'?cursor=second';
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('memberAgreement', 'Member agreement', 2)]));
        $this->api->answer('PATCH', '/api/v1/agreements/memberAgreement', 200, self::agreement('memberAgreement', 'Members agreement', 2));
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('memberAgreement', 'Members agreement', 2)]));
        $this->api->answer('PATCH', '/api/v1/agreements/memberAgreement', 200, self::agreement('memberAgreement', 'Members agreement', 2));

        $page = (string) $this->get('/admin/agreements')->getContent();
        $this->call('PATCH', '/admin/agreements/memberAgreement', ['name' => 'Members agreement', 'signaturesExpire' => 'no'], [], [], InPlace::fromModal($list))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $list);
        $html = (string) $this->get($list, InPlace::read('agreementsList'))->assertOk()->getContent();
        $elsewhere = $this->call('PATCH', '/admin/agreements/memberAgreement', ['name' => 'Members agreement', 'signaturesExpire' => 'no'], [], [], InPlace::fromModal('https://elsewhere.example/admin/agreements?cursor=second'));

        foreach (['addAgreement', 'changeAgreement', 'publishVersion'] as $opener) {
            $this->assertMatchesRegularExpression('#data-mh-modal(="")? data-mh-target="agreementsList" data-testid="'.$opener.'"#', $page);
        }
        $this->assertStringContainsString('Members agreement', InPlace::part($html, 'agreementsList'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Members agreement was changed.</div>', $html);
        $this->assertSame('second', $this->api->callsTo('GET', '/api/v1/agreements')[1]['query']['cursor'] ?? null, 'The list is read again at the page the person had.');
        $elsewhere->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/admin/agreements'));
    }

    public function test_an_agreement_added_in_the_modal_closes_into_the_list(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $list = url('/admin/agreements');
        $this->api->answer('POST', '/api/v1/agreements', 201, self::agreement('liabilityWaiver', 'Liability waiver', 1));
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 1)]));

        $this->call('POST', '/admin/agreements', ['name' => 'Liability waiver', 'key' => 'liabilityWaiver', 'text' => 'First line.', 'signaturesExpire' => 'no'], [], [], InPlace::fromModal($list))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $list);
        $html = (string) $this->get($list, InPlace::read('agreementsList'))->getContent();

        $this->assertStringContainsString('Liability waiver', InPlace::part($html, 'agreementsList'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Liability waiver is published. People sign it from now on.</div>', $html);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/agreements'));
    }

    public function test_a_version_published_in_the_modal_closes_into_the_list_and_a_refused_change_after_it_is_a_notice(): void
    {
        $this->signInHolding(['members.agreement.manage']);
        $list = url('/admin/agreements');
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 1)]));
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 201, self::version('liabilityWaiver', 2, 'Words.', true));
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 2)]));
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 201, [...self::version('liabilityWaiver', 3, 'New words.', true), 'signAgainBy' => '2030-02-01']);
        $this->api->answer('PATCH', '/api/v1/agreements/liabilityWaiver', 400, A::refusal('malformed', 'A signature counts for at most 36525 days.', ['signatureLifetimeDays' => 'Too many.']));
        $this->api->answer('GET', '/api/v1/agreements', 200, A::list([self::agreement('liabilityWaiver', 'Liability waiver', 3)]));

        $this->call('POST', '/admin/agreements/liabilityWaiver/versions', ['text' => 'Words.', 'signaturesExpire' => 'no'], [], [], InPlace::fromModal($list))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $list);
        $this->call('POST', '/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '2030-02-01', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '99999'], [], [], InPlace::fromModal($list))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $list);
        $html = (string) $this->get($list, InPlace::read('agreementsList'))->getContent();

        $this->assertStringContainsString('Version 3', InPlace::part($html, 'agreementsList'));
        $this->assertStringContainsString('role="alert" data-mh-notice data-testid="expiryNotChanged">Version 3 of Liability waiver is published. Everyone who signed an earlier version must sign it by 1 Feb 2030. Whether signatures expire was not changed: A signature counts for at most 36525 days.</div>', $html);
        $this->assertStringNotContainsString('data-testid="refusal"', $html, 'It is no refusal of a form.');
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/agreements/liabilityWaiver/versions'), 'Each version is published once.');
    }

    /**
     * An agreement as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  string  $name  Its name.
     * @param  int  $version  The number of the version people sign now.
     * @param  ?int  $lifetime  Whole days a signature counts; null for good.
     * @param  ?string  $holdsFrom  The day it holds memberships from; null for none.
     * @return array<string, mixed>
     */
    private static function agreement(string $key, string $name, int $version, ?int $lifetime = null, ?string $holdsFrom = null): array
    {
        return [
            'key' => $key, 'name' => $name, 'holdsMembershipsFrom' => $holdsFrom, 'signatureLifetimeDays' => $lifetime,
            'currentVersion' => ['number' => $version, 'takesEffectAt' => A::MOMENT, 'signAgainBy' => null], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A version as the API answers it.
     *
     * @param  string  $key  Its agreement's key.
     * @param  int  $number  Its number.
     * @param  string  $text  Its text.
     * @param  bool  $current  Whether people sign it now.
     * @return array<string, mixed>
     */
    private static function version(string $key, int $number, string $text, bool $current): array
    {
        return ['agreementKey' => $key, 'number' => $number, 'text' => $text, 'takesEffectAt' => A::MOMENT, 'signAgainBy' => null, 'current' => $current];
    }
}
