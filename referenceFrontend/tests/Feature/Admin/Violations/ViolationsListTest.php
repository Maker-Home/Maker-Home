<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Violations;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\ViolationAnswers as V;

/**
 * The Violations list in the menu's group Reports (docs/design.md VIO-10, ADM-1), with the client faked: the menu's entry, the
 * list's bar with its built-in views, a row's link to the violation's page carrying the list's address so the page
 * steps, the person by name, and a filter of the address sent to the API.
 */
final class ViolationsListTest extends AdminTestCase
{
    public function test_the_list_draws_each_violation_with_its_person_and_a_link_that_steps(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersViolationView, PermissionKey::MembersViolationTypeView);
        $this->api->always('GET', '/api/v1/violationTypes', 200, A::list([V::type('unsafe', 'Unsafe tool use')]));
        $this->api->respond('GET', '/api/v1/violations', 200, [...A::list([V::violation('saw', self::OTHER), V::violation('old', self::OTHER, ['status' => 'expired'])]), 'totalSize' => 2, 'totalSizeIsMore' => false]);
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'Jordan Ellis']));

        $page = $this->get('/admin/violations?status=counting')->assertOk();
        $html = (string) $page->getContent();

        $page->assertSee('<span class="nav-link-title">Violations</span>', false);
        foreach (['Counting', 'At a threshold', 'Withdrawn'] as $view) {
            $this->assertStringContainsString('>'.$view.'<', $html);
        }
        $this->assertSame(2, substr_count($html, 'data-testid="violationRow"'));
        $this->assertStringContainsString('href="http://localhost/admin/violations/'.A::id('saw').'?from=%2Fadmin%2Fviolations%3Fstatus%3Dcounting"', $html);
        $this->assertStringContainsString('Jordan Ellis', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.self::OTHER), 'A person on several rows is read once.');
        $this->assertSame('counting', $this->api->callsTo('GET', '/api/v1/violations')[0]['query']['status'] ?? null);
    }
}
