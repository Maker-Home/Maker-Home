<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Agreements\ShowSignAgreement;
use App\Http\Controllers\Portal\Agreements\SignAgreement;
use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Middleware\AnswerModal;
use App\Support\Portal\AgreementTick;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The page of its own that signs an agreement, the liability waiver among them (docs/design.md AGR-2,
 * AGR-5), and its form: the whole text as plain text, the line that says it is signed once and kept on
 * the profile, and the box ticked and the full name typed to sign it, the box required by the page and by
 * the form's handling; signing comes back to the event's panel it was opened from,
 * or to the profile, and opened in the modal over the profile closes into its card of agreements redrawn; a refusal comes back to the page in the server's words with the name typed; a person
 * who has signed is told so with the day and offered no form, unless a newer version asks them to sign
 * again by a day, when the form is drawn with both days; a newer version opens in its place; and a
 * visitor is sent to sign in.
 */
final class SignAgreementPageTest extends PortalTestCase
{
    /** The address of the page for version 3 of the waiver. */
    private const string PAGE = '/portal/agreements/liabilityWaiver/versions/3';

    public function test_the_page_draws_the_whole_text_and_the_form_and_its_way_back_is_the_event_it_was_opened_from(): void
    {
        $this->signInAsMember();
        $event = A::id('event');
        $this->scriptText();

        $html = (string) $this->get(self::PAGE.'?event='.$event)->assertOk()->getContent();

        $this->assertInOrder($html, ['href="http://localhost/events/'.$event.'"', 'Back to the event', ShowSignAgreement::PLAIN_TITLE,
            'You sign it once. It is kept on your profile and counts for every class and event.',
            'You take part at your own &lt;b&gt;risk&lt;/b&gt;.</p>', 'Sign it at the foot.</p>',
            'action="http://localhost'.self::PAGE.'/signature"', 'name="event" value="'.$event.'"',
            'type="checkbox"', 'name="agreed" value="1" required', 'I have read this and I agree.', 'Full name', 'name="nameAsSigned"', '>Sign</button>']);
        $this->assertStringNotContainsString('Your name, as you sign it', $html);
        $this->assertStringNotContainsString('<script', $this->part($html, 'agreementSignForm'), 'The form needs no script.');
    }

    public function test_the_page_takes_the_agreements_name_from_the_persons_list_and_opened_from_the_profile_goes_back_to_it(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing(false)]));

        $html = (string) $this->get(self::PAGE.'?event=not-an-event')->assertOk()->getContent();

        $this->assertInOrder($html, ['href="http://localhost/portal/profile"', 'Back to your profile', 'Liability waiver']);
        $this->assertStringNotContainsString('name="event"', $html, 'Only an event\'s id is carried.');
    }

    public function test_signing_sends_the_name_typed_and_the_version_drawn_once_and_comes_back_to_the_panel_it_was_opened_from(): void
    {
        $this->signInAsMember();
        $event = A::id('event');
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());

        $this->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'event' => $event])
            ->assertStatus(303)->assertRedirect('http://localhost/events/'.$event)->assertSessionHas('admin.done', SignAgreement::DONE);

        $call = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures')[0];
        $this->assertSame(['agreementKey' => 'liabilityWaiver', 'versionNumber' => 3, 'nameAsSigned' => 'Sample Member'], $call['body']);
        $this->assertSame(str_repeat('ab', 16), $call['headers']['Idempotency-Key'], 'A second press carries the same key, so it signs once.');
    }

    public function test_signing_from_the_profile_comes_back_to_the_profile(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());

        $this->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('cd', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile');
    }

    public function test_signed_in_the_modal_over_the_profile_it_closes_and_the_card_of_agreements_is_redrawn(): void
    {
        $this->signInAsMember(self::agreementsIncluded([self::standing(false)]));
        $profile = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $this->assertStringContainsString('href="/portal/agreements/liabilityWaiver/versions/3" data-mh-modal data-mh-target="'.ShowProfile::AGREEMENTS.'">Sign it</a>', $profile);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());

        $this->call('POST', self::PAGE.'/signature', ['idempotencyKey' => str_repeat('cd', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'], [], [], InPlace::fromModal(url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile'));
        $this->drawAfresh();
        $this->signInAsMember(self::agreementsIncluded([self::standing(true)]));
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::AGREEMENTS))->assertOk()->getContent();

        $this->assertStringNotContainsString('Sign it', InPlace::part($html, ShowProfile::AGREEMENTS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(SignAgreement::DONE).'</div>', $html);
    }

    public function test_opened_from_the_home_it_goes_back_there_and_signing_comes_back_home(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing(false)]));

        $html = (string) $this->get(self::PAGE.'?from=home')->assertOk()->getContent();

        $this->assertInOrder($html, ['href="http://localhost/portal"', 'Back to home', 'data-testid="agreementSignForm"', 'name="from" value="home"', '>Sign</button>']);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());
        $this->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'from' => 'home'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal')->assertSessionHas('admin.done', SignAgreement::DONE);
    }

    public function test_a_refusal_comes_back_to_the_page_in_the_servers_words_with_the_name_typed(): void
    {
        $this->signInAsMember();
        $event = A::id('event');
        $words = 'A newer version of the waiver has been published. Read and sign that one.';
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 409, A::refusal('versionNotCurrent', $words));

        $this->from(self::PAGE.'?event='.$event)->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Typed Name', 'event' => $event])
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'?event='.$event);
        $this->scriptText();
        $html = (string) $this->get(self::PAGE.'?event='.$event)->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="agreementSignForm"', e($words), 'checked', 'value="Typed Name"', '>Sign</button>']);
    }

    public function test_a_form_sent_without_the_box_ticked_signs_nothing_and_comes_back_with_the_name_typed(): void
    {
        $this->signInAsMember();
        $event = A::id('event');

        $this->from(self::PAGE.'?event='.$event)->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ef', 16), 'nameAsSigned' => 'Typed Name', 'event' => $event])
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'?event='.$event);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures'), 'Nothing is signed without the box ticked.');
        $this->scriptText();
        $html = (string) $this->get(self::PAGE.'?event='.$event)->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="agreementSignForm"', AgreementTick::NOT_TICKED, 'is-invalid', 'aria-invalid="true"', 'Tick this box to sign.', 'value="Typed Name"', '>Sign</button>']);
        $this->assertSame(1, substr_count($html, 'Tick this box to sign.'), 'The box\'s own line is shown once.');
    }

    public function test_a_person_who_has_signed_is_told_so_with_the_day_and_offered_no_form(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing(true)]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('You signed it on 15 Jan 2030. It is kept on your profile.', $html);
        $this->assertStringNotContainsString('agreementSignForm', $html);
    }

    public function test_a_person_current_by_an_earlier_version_who_must_sign_again_by_a_day_is_drawn_the_form_with_both_days(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([[...self::standing(true), 'signAgainBy' => '2030-02-01']]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertInOrder($html, ['You signed an earlier version on 15 Jan 2030. Sign this one by 1 Feb 2030.', 'You take part at your own', 'data-testid="agreementSignForm"', '>Sign</button>']);
        $this->assertStringNotContainsString('You sign it once.', $html);
        $this->assertStringNotContainsString('You signed it on', $html);
    }

    public function test_a_version_no_longer_current_opens_the_current_one_and_one_not_on_file_is_not_found(): void
    {
        $this->signInAsMember();
        $event = A::id('event');
        $this->scriptText(current: false);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([[...self::standing(false), 'currentVersionNumber' => 4]]));

        $this->get(self::PAGE.'?event='.$event)->assertStatus(303)->assertRedirect('http://localhost/portal/agreements/liabilityWaiver/versions/4?event='.$event);
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/9', 404, A::refusal('notFound', 'There is no such version.'));
        $this->get('/portal/agreements/liabilityWaiver/versions/9')->assertNotFound();
        $this->get('/portal/agreements/Not-a-key/versions/3')->assertNotFound();
    }

    public function test_a_visitor_is_sent_to_sign_in_and_nothing_is_signed(): void
    {
        $this->get(self::PAGE)->assertRedirect();
        $this->post(self::PAGE.'/signature', ['nameAsSigned' => 'Sample Member'])->assertRedirect();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures'));
    }

    /**
     * Script the text of version 3 of the waiver.
     *
     * @param  bool  $current  Whether it is the current version.
     */
    private function scriptText(bool $current = true): void
    {
        $this->api->answer('GET', '/api/v1/agreements/liabilityWaiver/versions/3', 200, [
            'agreementKey' => 'liabilityWaiver', 'number' => 3, 'text' => "You take part at your own <b>risk</b>.\n\nSign it at the foot.", 'takesEffectAt' => A::MOMENT, 'signAgainBy' => null, 'current' => $current,
        ]);
    }

    /**
     * Where the person stands in the waiver, as listPersonAgreements answers it.
     *
     * @param  bool  $current  Whether they are current in it, by one signature.
     * @return array<string, mixed>
     */
    private static function standing(bool $current): array
    {
        return ['personId' => A::id('signedIn'), 'agreementKey' => 'liabilityWaiver', 'name' => 'Liability waiver', 'currentVersionNumber' => 3, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => $current ? [self::signature()] : []];
    }

    /**
     * A signature of version 3 of the waiver, as the server answers it.
     *
     * @return array<string, mixed>
     */
    private static function signature(): array
    {
        return ['id' => A::id('signature'), 'personId' => A::id('signedIn'), 'agreementKey' => 'liabilityWaiver', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true];
    }

    /**
     * Assert that the parts stand in the page in this order.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $parts  What it holds, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'The page holds, in order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * The element of the page that a test id marks, from its opening tag on.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The test id.
     */
    private function part(string $html, string $id): string
    {
        $start = strpos($html, 'data-testid="'.$id.'"');
        $this->assertNotFalse($start, 'The page holds '.$id.'.');
        $end = strpos($html, '</form>', $start);

        return substr($html, $start, $end === false ? null : $end - $start);
    }
}
