<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase;
use App\Support\Admin\RecoveryWords;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * An admin's extension of the grace of the membership a recovery case is for (docs/design.md PAY-26),
 * with the client faked: Extend grace on a membership's case and not on another, drawn disabled without
 * the permission and where the case gives no last day of grace, its form filled from the extension that
 * stands, sent and redrawn in place, a refusal beside its field, Remove extension, and the Grace ends row.
 */
final class RecoveryGraceExtensionTest extends AdminScreenTestCase
{
    /** Everything an admin who works cases holds. */
    private const array WORKS = ['money.recoveryCase.view', 'money.recoveryCase.view', 'money.graceExtension.delete', 'money.graceExtension.edit', 'money.recoveryCase.close', 'money.recoveryCase.edit', 'money.recoveryCase.hold', 'money.recoveryCase.release', 'money.recoveryCase.edit', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'money.account.view'];

    /** The membership's grace extension as the API gives it. */
    private const string EXTENSION_PATH = '/api/v1/memberships/%s/graceExtension';

    /**
     * An open case of a membership's term in grace, as an admin reads it.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function graceCase(array $fields = []): array
    {
        return B::recoveryCase('case', [
            'standing' => 'withAdmins',
            'nextStep' => null,
            'linkOpenedAt' => null,
            'lastMessageAt' => null,
            'lastContactAt' => null,
            'hold' => null,
            'graceEndsOn' => '2030-01-15',
            'graceExtension' => null,
            'included' => ['messages' => A::list([]), 'notes' => A::list([])],
            ...$fields,
        ]);
    }

    /**
     * An extension that stands.
     *
     * @return array<string, mixed>
     */
    private static function extension(): array
    {
        return [
            'until' => '2030-02-20',
            'reason' => 'Lost their job',
            'extendedAt' => A::MOMENT,
            'extendedBy' => A::personSummary('writer', 'Sample Treasurer'),
            'extendedByIntegrationKeyId' => null,
        ];
    }

    /**
     * The membership's answer to a change of its grace, as the client reads it.
     *
     * @return array<string, mixed>
     */
    private static function membership(): array
    {
        return [...B::membership(), 'graceExtension' => self::extension()];
    }

    /** The API's path of the membership's grace extension. */
    private static function extensionPath(): string
    {
        return sprintf(self::EXTENSION_PATH, A::id('membership'));
    }

    public function test_extend_grace_is_drawn_for_a_membership_case_opening_a_modal_that_redraws_the_head_and_not_for_another_type(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase());
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['type' => 'itemTerm', 'graceEndsOn' => null]));

        $membership = (string) $this->get('/admin/recoveryCases/'.A::id('case'))->getContent();
        $item = $this->get('/admin/recoveryCases/'.A::id('case'));

        $this->assertStringContainsString('href="http://localhost/admin/recoveryCases/'.A::id('case').'/graceExtension" data-mh-modal data-mh-target="'.ShowRecoveryCase::HEAD.'" data-testid="extendGrace">Extend grace</a>', $membership);
        $item->assertDontSee('data-testid="extendGrace"', false)->assertDontSee('Grace ends');
    }

    public function test_extend_grace_and_remove_extension_are_drawn_disabled_for_a_person_who_may_not_work_cases(): void
    {
        $this->signInHolding(['money.recoveryCase.view']);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['graceExtension' => self::extension()]));

        $page = $this->get('/admin/recoveryCases/'.A::id('case'));

        self::assertControlDisabled($page, 'extendGrace');
        self::assertControlDisabled($page, 'clearGraceExtension');
    }

    public function test_extend_grace_is_drawn_disabled_in_the_apis_words_where_the_case_gives_no_last_day_of_grace(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['graceEndsOn' => null]));

        $page = $this->get('/admin/recoveryCases/'.A::id('case'));

        $control = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="extendGrace"]');
        $this->assertNotNull($control);
        $this->assertSame('BUTTON', $control->tagName);
        $this->assertTrue($control->hasAttribute('disabled'));
        $this->assertSame(RecoveryWords::NOT_IN_GRACE, $control->getAttribute('title'));
        $page->assertSeeInOrder(['Grace ends', 'Not in grace']);
    }

    public function test_the_form_is_filled_from_the_extension_that_stands(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['graceExtension' => self::extension()]));

        $form = $this->get('/admin/recoveryCases/'.A::id('case').'/graceExtension');

        self::assertAdminPage($form);
        $form->assertSee('Extend grace')->assertSee('name="_method" value="PUT"', false)
            ->assertSee('value="2030-02-20"', false)->assertSee('>Lost their job</textarea>', false);
    }

    public function test_a_submit_sends_the_day_and_the_reason_and_comes_back_to_the_case_whose_page_shows_the_extension(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase());
        $this->api->answer('PUT', self::extensionPath(), 200, self::membership());
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['graceEndsOn' => '2030-02-20', 'graceExtension' => self::extension()]));

        $this->put('/admin/recoveryCases/'.A::id('case').'/graceExtension', ['etag' => '"rTestTag"', 'until' => '2030-02-20', 'reason' => ' Lost their job '])
            ->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertSame(['until' => '2030-02-20', 'reason' => 'Lost their job'], $this->api->callsTo('PUT', self::extensionPath())[0]['body']);
        $this->assertSame('Grace is extended to 20 Feb 2030.', session('admin.done'));

        $this->get('/admin/recoveryCases/'.A::id('case'))
            ->assertSeeInOrder(['Grace ends', '20 Feb 2030', 'Extended to 20 Feb 2030 by Sample Treasurer: Lost their job.', 'Remove extension']);
    }

    public function test_a_refusal_of_the_day_is_drawn_beside_its_field_in_the_apis_words(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase());
        $this->api->answer('PUT', self::extensionPath(), 400, A::refusal('malformed', 'Nothing was changed.', ['until' => 'Choose a day no more than 90 days from today, on or before 2030-04-14.']));

        $this->assertBackWithRefusal($this->put('/admin/recoveryCases/'.A::id('case').'/graceExtension', ['etag' => '"rTestTag"', 'until' => '2030-09-01', 'reason' => 'Lost their job']),
            'http://localhost/admin/recoveryCases/'.A::id('case').'/graceExtension', 'Choose a day no more than 90 days from today, on or before 2030-04-14.', 'extendGrace-until');
    }

    public function test_remove_extension_sends_the_clear_and_comes_back_to_the_case(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['graceExtension' => self::extension()]));
        $this->api->answer('DELETE', self::extensionPath(), 200, B::membership());

        $page = (string) $this->get('/admin/recoveryCases/'.A::id('case'))->getContent();
        $this->assertStringContainsString('action="http://localhost/admin/recoveryCases/'.A::id('case').'/graceExtension" data-mh-target="'.ShowRecoveryCase::HEAD.'"', $page);
        $this->assertStringContainsString('Remove the extension?', $page);

        $this->delete('/admin/recoveryCases/'.A::id('case').'/graceExtension', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertCount(1, $this->api->callsTo('DELETE', self::extensionPath()));
        $this->assertSame('The extension is removed. Grace ends when the plan says.', session('admin.done'));
    }

    public function test_the_grace_ends_row_shows_the_day_without_an_extension(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase());

        $page = $this->get('/admin/recoveryCases/'.A::id('case'));

        $page->assertSeeInOrder(['Grace ends', '15 Jan 2030', 'Next step'])->assertDontSee('data-testid="graceExtension"', false)->assertDontSee('Remove extension');
    }

    public function test_a_refusal_of_the_clear_is_drawn_under_the_extension(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['graceExtension' => self::extension()]));
        $this->api->answer('DELETE', self::extensionPath(), 409, A::refusal('noGraceExtension', 'This membership has no extension of its grace to remove.'));

        $this->delete('/admin/recoveryCases/'.A::id('case').'/graceExtension', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $html = (string) $this->get('/admin/recoveryCases/'.A::id('case'))->getContent();

        $refusal = strpos($html, 'This membership has no extension of its grace to remove.');
        $this->assertNotFalse($refusal);
        $this->assertGreaterThan(strpos($html, 'data-testid="graceExtension"'), $refusal);
        $this->assertLessThan(strpos($html, 'Next step'), $refusal, 'The refusal is drawn in the Grace ends row.');
    }

    public function test_extend_grace_or_its_removal_sent_for_a_case_of_another_type_is_refused_on_the_cases_page(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::graceCase(['type' => 'itemTerm', 'graceEndsOn' => null]));
        $case = 'http://localhost/admin/recoveryCases/'.A::id('case');

        $this->put('/admin/recoveryCases/'.A::id('case').'/graceExtension', ['etag' => '"rTestTag"', 'until' => '2030-02-20', 'reason' => 'Lost their job'])->assertRedirect($case);
        $extended = $this->get($case);
        $this->delete('/admin/recoveryCases/'.A::id('case').'/graceExtension', ['etag' => '"rTestTag"'])->assertRedirect($case);
        $cleared = $this->get($case);

        $extended->assertOk()->assertSee('Only a case of a membership has grace to extend.');
        $cleared->assertOk()->assertSee('Only a case of a membership has grace to extend.');
        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')), 'Nothing is sent.');
    }
}
