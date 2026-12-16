<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Violations;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Violations\ListViolationTypes;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\ViolationAnswers as V;
use Tests\Support\InPlace;

/**
 * The Violation types page (docs/design.md VIO-1, VIO-10), with the client faked: the card Thresholds with the
 * two settings and its form, which sends the ending threshold first where the suspension one rises above it;
 * the types by name, a retired one greyed with no Delete; New violation type's page and its Create; a type's
 * page, which is its form, and its Save, which sends only what changed; and each control drawn disabled for a
 * person who may only see the types.
 */
final class ViolationTypesScreensTest extends AdminTestCase
{
    private const string TYPES = '/api/v1/violationTypes';

    private const string SUSPEND = '/api/v1/settings/violationSuspendAtPoints';

    private const string END = '/api/v1/settings/violationEndAtPoints';

    /** Everything the page offers. */
    private const array EVERY = [PermissionKey::MembersViolationTypeView, PermissionKey::MembersViolationTypeCreate, PermissionKey::MembersViolationTypeEdit, PermissionKey::MembersViolationTypeDelete, PermissionKey::SystemSettingView, PermissionKey::SystemSettingEdit];

    public function test_the_page_draws_the_thresholds_and_the_types_each_leading_to_its_page_and_a_retired_one_greyed(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', self::TYPES, 200, A::list([V::type('safety', 'Safety violation', ['points' => 2, 'usualConsequence' => 'A written warning']), V::type('mess', 'Left a mess', ['retiredAt' => self::at('-2 days'), 'personIsTold' => false])]));
        $this->api->respond('GET', self::SUSPEND, 200, V::setting('violationSuspendAtPoints', 2));
        $this->api->respond('GET', self::END, 200, V::setting('violationEndAtPoints', 3));

        $page = $this->get('/admin/violation-types')->assertOk();
        $html = (string) $page->getContent();

        $page->assertSee('<span class="nav-link-title">Violation types</span>', false);
        $thresholds = InPlace::part($html, ListViolationTypes::THRESHOLDS);
        $this->assertStringContainsString('Suspension at', $thresholds);
        $this->assertStringContainsString('2 points', $thresholds);
        $this->assertStringContainsString('3 points', $thresholds);
        $this->assertStringContainsString('href="http://localhost/admin/violation-types/thresholds" data-mh-modal="" data-mh-target="violationThresholds"', $thresholds);
        $rows = InPlace::part($html, ListViolationTypes::ROWS);
        $this->assertStringContainsString('href="http://localhost/admin/violation-types/'.A::id('safety').'" data-testid="violationTypeLink">Safety violation</a>', $rows);
        $this->assertStringContainsString('A written warning', $rows);
        $this->assertStringContainsString('365 days', $rows);
        $this->assertStringContainsString('Delete Safety violation?', $rows);
        $this->assertStringNotContainsString('Delete Left a mess?', $rows, 'A retired type has nothing to press.');
        $this->assertStringContainsString('data-testid="retired"', $rows);
    }

    public function test_a_person_who_may_only_see_the_types_finds_new_edit_and_delete_disabled_and_no_threshold_read(): void
    {
        $this->holding(PermissionKey::MembersViolationTypeView);
        $this->api->respond('GET', self::TYPES, 200, A::list([V::type('safety', 'Safety violation')]));

        $page = $this->get('/admin/violation-types')->assertOk();

        foreach (['newViolationType', 'editThresholds', 'retireViolationType'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $this->assertStringContainsString(NoPermission::WORDS, InPlace::part((string) $page->getContent(), ListViolationTypes::THRESHOLDS));
        $this->assertSame([], $this->api->callsTo('GET', self::SUSPEND), 'The thresholds are read only by a person who may read the settings.');
    }

    public function test_the_new_types_page_draws_create_disabled_for_one_who_may_not_make_types(): void
    {
        $this->holding(PermissionKey::MembersViolationTypeView);

        $page = $this->get('/admin/violation-types/new')->assertOk();

        $page->assertSee('<h1', false)->assertSee('New violation type');
        $this->assertMatchesRegularExpression('#<input[^>]*name="name"[^>]*disabled#', (string) $page->getContent());
    }

    public function test_a_new_type_is_sent_with_its_six_fields_and_its_key_and_leads_to_its_page(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::TYPES, 201, V::type('safety', 'Safety violation'));

        $this->post('/admin/violation-types', [
            'name' => ' Safety violation ', 'description' => '', 'points' => '2', 'countsForDays' => '180', 'usualConsequence' => 'A written warning', 'idempotencyKey' => str_repeat('k', 32),
        ])->assertRedirect('http://localhost/admin/violation-types/'.A::id('safety'));

        $sent = $this->api->callsTo('POST', self::TYPES);
        $this->assertSame([['name' => 'Safety violation', 'points' => 2, 'countsForDays' => 180, 'description' => null, 'personIsTold' => false, 'usualConsequence' => 'A written warning']], array_column($sent, 'body'));
        $this->assertSame(str_repeat('k', 32), $sent[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_types_page_is_its_form_and_save_sends_only_what_changed_with_its_tag(): void
    {
        $this->holding(...self::EVERY);
        $type = V::type('safety', 'Safety violation', ['usualConsequence' => 'A written warning']);
        $this->api->respond('GET', self::TYPES.'/'.A::id('safety'), 200, $type);

        $page = (string) $this->get('/admin/violation-types/'.A::id('safety'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="violationTypeForm"', InPlace::part($page, 'violationTypeDetails'));
        $this->assertMatchesRegularExpression('#name="name"[^>]*value="Safety violation"#', $page);

        $this->api->respond('GET', self::TYPES.'/'.A::id('safety'), 200, $type);
        $this->api->respond('PATCH', self::TYPES.'/'.A::id('safety'), 200, ['etag' => '"r1bac33410073fdc8d77b03ba254ea721"', ...$type, 'points' => 2]);
        $this->patch('/admin/violation-types/'.A::id('safety'), [
            'name' => 'Safety violation', 'description' => '', 'points' => '2', 'countsForDays' => '365', 'personIsTold' => '1', 'usualConsequence' => 'A written warning', 'etag' => V::TYPE_TAG,
        ])->assertRedirect('http://localhost/admin/violation-types/'.A::id('safety'))->assertSessionHas('admin.done', 'Violation type saved');

        $sent = $this->api->callsTo('PATCH', self::TYPES.'/'.A::id('safety'));
        $this->assertSame([['points' => 2]], array_column($sent, 'body'));
        $this->assertSame(V::TYPE_TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    public function test_thresholds_raised_past_the_ending_one_send_the_ending_one_first_and_redraw_the_card(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('PUT', self::END, 200, V::setting('violationEndAtPoints', 9));
        $this->api->respond('PUT', self::SUSPEND, 200, V::setting('violationSuspendAtPoints', 7));

        $this->post('/admin/violation-types/thresholds', [
            'suspendAtPoints' => '7', 'endAtPoints' => '9', 'drawnSuspendAtPoints' => '2', 'drawnEndAtPoints' => '3',
            'etag' => ['violationSuspendAtPoints' => '"r11111111111111111111111111111111"', 'violationEndAtPoints' => '"r22222222222222222222222222222222"'],
        ])->assertRedirect('http://localhost/admin/violation-types')->assertSessionMissing('admin.done');

        $puts = array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] === 'PUT'));
        $this->assertSame([self::END, self::SUSPEND], array_column($puts, 'path'), 'The ending threshold rises first, so the suspension one is never above it.');
        $this->assertSame([['value' => 9], ['value' => 7]], array_column($puts, 'body'));
        $this->assertSame('"r22222222222222222222222222222222"', $puts[0]['headers']['If-Match'] ?? null);
    }
}
