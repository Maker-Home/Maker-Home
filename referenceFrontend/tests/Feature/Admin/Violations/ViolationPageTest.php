<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Violations;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Violations\ShowViolation;
use App\Http\Middleware\RespondToModal;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\ViolationAnswers as V;
use Tests\Support\InPlace;

/**
 * A violation's own page (docs/design.md VIO-2, VIO-7, VIO-8, D317), a record's page that is its form, with the
 * client faked: the head with the type and the day, the status and Withdraw in More; the form's fields, Save
 * sending only what changed with the tag; the files with Add and Remove; the review, or Review for the board;
 * the aside with the person by name; stepping through the Violations list it was opened from; every control
 * drawn disabled for an admin who may only read violations; and a withdrawn violation read only.
 */
final class ViolationPageTest extends AdminTestCase
{
    private const string API = '/api/v1/violations/';

    /** Everything the page offers. */
    private const array EVERY = [PermissionKey::MembersPersonView, PermissionKey::MembersViolationView, PermissionKey::MembersViolationEdit, PermissionKey::MembersViolationWithdraw, PermissionKey::MembersViolationReview];

    public function test_the_page_is_the_violations_form_with_its_files_review_and_aside_and_steps_through_the_list(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', self::API.A::id('saw'), 200, V::violation('saw', self::OTHER, [
            'links' => ['https://example.org/photo'], 'files' => [['id' => A::id('file'), 'type' => 'pdf', 'sizeBytes' => 2048, 'createdAt' => self::at('-1 day')]],
        ]));
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'Jordan Ellis']));
        $this->api->respond('GET', self::API.A::id('saw').'/neighbors', 200, ['etag' => '"rfbbbf2ea2a259c9ad27270c6c3d15d56"', 'previous' => null, 'next' => ['id' => A::id('next'), 'etag' => V::TAG, 'name' => 'Next one'], 'place' => 1, 'totalSize' => 2, 'totalSizeIsMore' => false, 'inList' => true]);

        $html = (string) $this->get('/admin/violations/'.A::id('saw').'?from='.rawurlencode('/admin/violations?status=counting'))->assertOk()->getContent();

        $head = InPlace::part($html, 'violationHead');
        $this->assertStringContainsString('Unsafe tool use, 10 Jan 2030', $head);
        $this->assertStringContainsString('data-testid="withdrawViolation"', $head);
        $this->assertStringContainsString('data-testid="next"', $head, 'It steps through the list it was opened from.');
        $form = InPlace::part($html, ShowViolation::FORM_PART);
        $this->assertStringContainsString('Ran the table saw with the blade guard off.</textarea>', $form);
        $this->assertMatchesRegularExpression('#name="links\[0\]\[address\]"[^>]*value="https://example.org/photo"#', $form);
        $files = InPlace::part($html, 'violationFiles');
        $this->assertStringContainsString('href="http://localhost/admin/violations/'.A::id('saw').'/files/'.A::id('file').'"', $files);
        $this->assertStringContainsString('Remove file 1?', $files);
        $this->assertStringContainsString('data-testid="reviewViolation"', InPlace::part($html, 'violationReview'));
        $this->assertStringContainsString('data-testid="violationPerson">Jordan Ellis</a>', $head, 'The person stands in the head, by name.');
        $this->assertStringContainsString('data-testid="countsUntil">Until', $head);
        $this->assertStringContainsString('data-testid="violationRecorded"', InPlace::part($html, 'violationRecord'));
    }

    public function test_an_admin_who_may_only_read_violations_finds_save_withdraw_add_remove_and_review_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersViolationView);
        $this->api->respond('GET', self::API.A::id('saw'), 200, V::violation('saw', self::OTHER, ['files' => [['id' => A::id('file'), 'type' => 'png', 'sizeBytes' => 10, 'createdAt' => self::at('-1 day')]]]));
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));

        $page = $this->get('/admin/violations/'.A::id('saw'))->assertOk();

        foreach (['addViolationFile', 'removeViolationFile', 'reviewViolation'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $head = InPlace::part((string) $page->getContent(), 'violationHead');
        InPlace::assertDisabledIn($head, 'withdrawViolation');
        $this->assertMatchesRegularExpression('#<textarea[^>]*name="happened"[^>]*disabled#', (string) $page->getContent());
        $this->assertStringContainsString(NoPermission::WORDS, $head);
    }

    public function test_a_withdrawn_violation_is_read_only_with_who_withdrew_it_and_why(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', self::API.A::id('saw'), 200, V::violation('saw', self::OTHER, [
            'status' => 'withdrawn', 'withdrawnAt' => self::at('-1 day'), 'withdrawReason' => 'Recorded on the wrong person',
            'withdrawnBy' => ['id' => A::id('board'), 'etag' => '"r8d3a5b0c1e2f3a4b5c6d7e8f9a0b1c2d"', 'name' => 'Sample Board', 'photoUrl' => null],
        ]));
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));

        $html = (string) $this->get('/admin/violations/'.A::id('saw'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="withdrawViolation"', $html);
        $this->assertStringNotContainsString('data-testid="addViolationFile"', $html);
        $this->assertStringNotContainsString('form="violationForm"', InPlace::part($html, 'violationHead'), 'It has no Save.');
        $this->assertStringContainsString('<fieldset disabled="">', InPlace::part($html, ShowViolation::FORM_PART));
        $this->assertStringContainsString('Recorded on the wrong person', InPlace::part($html, 'violationRecord'));
        $this->assertStringContainsString('Sample Board', InPlace::part($html, 'violationRecord'));
    }

    public function test_save_sends_only_what_changed_with_the_tag_a_place_as_one_of_two(): void
    {
        $this->holding(...self::EVERY);
        $violation = V::violation('saw', self::OTHER, ['area' => ['id' => A::id('woodshop'), 'etag' => V::TYPE_TAG, 'name' => 'Wood shop']]);
        $this->api->respond('GET', self::API.A::id('saw'), 200, $violation);
        $this->api->respond('PATCH', self::API.A::id('saw'), 200, $violation);

        $this->patch('/admin/violations/'.A::id('saw'), [
            'happened' => 'Ran the table saw with the blade guard off.', 'wordsForPerson' => 'Please keep the guard on.', 'consequence' => 'A written warning',
            'place' => 'tool:'.A::id('saw'), 'links' => [['address' => '']], 'etag' => V::TAG,
        ])->assertRedirect('http://localhost/admin/violations/'.A::id('saw'))->assertSessionHas('admin.done', 'Violation saved');

        $sent = $this->api->callsTo('PATCH', self::API.A::id('saw'));
        $this->assertSame([['wordsForPerson' => 'Please keep the guard on.', 'areaId' => null, 'toolId' => A::id('saw')]], array_column($sent, 'body'));
        $this->assertSame(V::TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    public function test_review_from_the_page_sends_the_words_with_the_tag_and_redraws_the_page(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::API.A::id('saw').'/review', 200, V::violation('saw', self::OTHER, ['review' => ['words' => 'Warned.', 'reviewedBy' => null, 'reviewedByIntegrationKey' => null, 'reviewedAt' => self::at('-1 minute')]]));

        $page = 'http://localhost/admin/violations/'.A::id('saw');
        $this->call('POST', '/admin/violations/'.A::id('saw').'/review', ['words' => ' Warned. ', 'etag' => V::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);

        $sent = $this->api->callsTo('POST', self::API.A::id('saw').'/review');
        $this->assertSame([['words' => 'Warned.']], array_column($sent, 'body'));
        $this->assertSame(V::TAG, $sent[0]['headers']['If-Match'] ?? null);
    }
}
