<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Violations;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PersonViolationsReader;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\Admin\ViolationAnswers as V;
use Tests\Support\InPlace;

/**
 * The Violations tab of a person's page (docs/design.md VIO-10, ADM-2), with the client faked: the person's
 * violations with each row's status, Open and Withdraw, the Tally from the person's read with the two
 * thresholds and its Review, the Last review, and the Summary's line; every control drawn disabled for an admin
 * who may only read violations; the tab drawn disabled, with none of its reads made, for one who may not; and
 * Withdraw from a row, which redraws the tab's parts in place.
 */
final class PersonViolationsSectionTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    /** What an admin of the board holds. */
    private const array BOARD = [PermissionKey::MembersPersonView, PermissionKey::MembersViolationView, PermissionKey::MembersViolationCreate, PermissionKey::MembersViolationEdit, PermissionKey::MembersViolationWithdraw, PermissionKey::MembersViolationReview, PermissionKey::SystemSettingView];

    public function test_the_tab_draws_the_violations_the_tally_at_the_suspension_threshold_and_the_last_review(): void
    {
        $this->holding(...self::BOARD);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['violations' => V::tally(2, 2, 'suspend')]));
        $this->api->respond('GET', self::PERSON.'/violations', 200, A::list([
            V::violation('newest', self::OTHER),
            V::violation('reviewed', self::OTHER, ['review' => ['words' => 'Spoke with the person.', 'reviewedBy' => ['id' => A::id('board'), 'etag' => '"r8d3a5b0c1e2f3a4b5c6d7e8f9a0b1c2d"', 'name' => 'Sample Board', 'photoUrl' => null], 'reviewedByIntegrationKey' => null, 'reviewedAt' => self::at('-5 days')]]),
            V::violation('gone', self::OTHER, ['status' => 'withdrawn', 'points' => 1, 'withdrawnAt' => self::at('-1 day'), 'withdrawReason' => 'Recorded on the wrong person']),
        ]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $section = PersonPageAnswers::section($html, PersonSections::VIOLATIONS);

        $this->assertStringContainsString('href="#violations" id="violationsTab" role="tab"', InPlace::part($html, 'personHead'));
        $this->assertSame(3, substr_count($section, 'data-testid="personViolation"'));
        $this->assertStringContainsString('Ran the table saw with the blade guard off.', $section);
        $this->assertStringContainsString('Recorded on the wrong person', $section);
        $this->assertSame(2, substr_count($section, 'data-testid="withdrawViolation"'), 'A withdrawn violation has no Withdraw.');
        $this->assertStringContainsString('href="http://localhost/admin/violations/'.A::id('newest').'/withdraw?on=person"', $section);
        $this->assertStringContainsString('href="http://localhost/admin/violations/'.A::id('newest').'?from=%2Fadmin%2Fpeople%2F'.self::OTHER.'"', $section);
        $tally = InPlace::part($html, PersonViolationsReader::TALLY);
        $this->assertStringContainsString('At the suspension threshold', $tally);
        $this->assertStringContainsString('2 points', $tally);
        $this->assertStringContainsString('3 points', $tally);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::OTHER.'/violations/review"', $tally);
        $this->assertStringContainsString('Spoke with the person.', InPlace::part($html, PersonViolationsReader::REVIEW));
        $this->assertStringContainsString('2 points, at the suspension threshold', InPlace::part($html, 'personSummary'));
    }

    public function test_an_admin_who_may_only_read_violations_finds_record_withdraw_and_review_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersViolationView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['violations' => V::tally(1, 1)]));
        $this->api->respond('GET', self::PERSON.'/violations', 200, A::list([V::violation('newest', self::OTHER)]));

        $page = $this->get(self::PAGE)->assertOk();

        foreach (['recordViolation', 'withdrawViolation', 'reviewNewestViolation'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $this->assertStringContainsString('Not shown', InPlace::part((string) $page->getContent(), PersonViolationsReader::TALLY), 'The thresholds are not read without the settings.');
    }

    public function test_an_admin_who_may_not_read_violations_finds_the_tab_disabled_and_nothing_of_it_read(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::SystemSettingView);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a class="opacity-50" id="violationsTab" role="tab" aria-disabled="true" aria-selected="false" title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="sectionOff">Violations#', $html);
        $this->assertSame('', PersonPageAnswers::section($html, PersonSections::VIOLATIONS), 'No section is drawn for the tab.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/violations'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/violationSuspendAtPoints'));
    }

    public function test_withdraw_from_a_row_sends_the_reason_with_the_tag_and_redraws_the_tabs_parts(): void
    {
        $this->holding(...self::BOARD);
        $this->api->respond('GET', '/api/v1/violations/'.A::id('newest'), 200, V::violation('newest', self::OTHER));

        $form = (string) $this->get('/admin/violations/'.A::id('newest').'/withdraw?on=person')->assertOk()->getContent();
        $this->assertStringContainsString('name="on" value="person"', $form);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::OTHER.'#violations"', $form, 'Cancel leads back to the tab.');

        $this->api->respond('POST', '/api/v1/violations/'.A::id('newest').'/withdraw', 200, V::violation('newest', self::OTHER, ['status' => 'withdrawn', 'withdrawnAt' => self::at('-1 minute'), 'withdrawReason' => 'Wrong person.']));
        $this->call('POST', '/admin/violations/'.A::id('newest').'/withdraw', ['reason' => ' Wrong person. ', 'on' => 'person', 'etag' => V::TAG, 'idempotencyKey' => str_repeat('w', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);

        $sent = $this->api->callsTo('POST', '/api/v1/violations/'.A::id('newest').'/withdraw');
        $this->assertSame([['reason' => 'Wrong person.']], array_column($sent, 'body'));
        $this->assertSame(V::TAG, $sent[0]['headers']['If-Match'] ?? null);
    }
}
