<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The agreement pages (docs/design.md AGR-1 to AGR-3, W-18), with the client faked: the Agreements page
 * with each agreement's version, how long a signature counts and whether it holds memberships; the form
 * that makes one with its first text, asking whether signatures expire with "no" chosen; the form that
 * changes one; publishing a new version, which asks the same question and changes the agreement only
 * where the answer changed; a version shown whole; and the menu entry and each change, which a role
 * without the permission is shown disabled.
 */
final class AgreementsScreensTest extends AdminScreenTestCase
{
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
        $form->assertSeeInOrder(['Publish a new version of Liability waiver', 'Everyone who signed an earlier version stays current', 'Text', 'The text people sign now.', 'Do signatures expire?', 'Publish version 3']);
        $form->assertSee('name="signaturesExpire" value="no" checked', false);
        $this->api->answer('POST', '/api/v1/agreements/liabilityWaiver/versions', 201, self::version('liabilityWaiver', 3, 'New words.', true));
        $this->post('/admin/agreements/liabilityWaiver/versions', ['text' => 'New words.', 'signaturesExpire' => 'no'])->assertRedirect('/admin/agreements');

        $this->assertSame(['text' => 'New words.'], $this->api->callsTo('POST', '/api/v1/agreements/liabilityWaiver/versions')[0]['body']);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/agreements/liabilityWaiver'), 'The answer stands, so the agreement is not changed.');
        $this->assertSame('Version 3 of Liability waiver is published. Everyone who signed an earlier version stays current.', session('admin.done'));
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

        $page->assertSee('Version 3 of Liability waiver is published. Everyone who signed an earlier version stays current. Whether signatures expire was not changed.');
        $page->assertSee('A signature counts for at most 36525 days.');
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
