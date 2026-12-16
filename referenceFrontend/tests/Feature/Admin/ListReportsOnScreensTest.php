<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\AccessRecords\AccessRecordList;
use App\Http\Controllers\Admin\BillingSwitch\StorageAtTheStoreList;
use App\Http\Controllers\Admin\Certifications\CertificationList;
use App\Http\Controllers\Admin\Keys\IntegrationKeyList;
use App\Http\Controllers\Admin\Places\ToolList;
use App\Http\Controllers\Admin\Programs\ProgramList;
use App\Http\Controllers\Admin\Sessions\ManagedSessionList;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\ListUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Views on the lists whose report the server has (docs/design.md REP-3, ADM-1): the admin's sessions, the
 * access record, the tools, the integration keys, the storage billed at the store, the certifications and
 * the programs, each through the whole frontend with the API faked. Each registers its declaration with
 * its report, and the bar's Views holds the saved views of that report with Save as new view. No list is
 * exported from its page, so none draws Export and none reads the catalogue of reports. A view saved on
 * the list of people keeps its program, whether it was completed and a coming registration. The storage
 * the page fixes to the store keeps who bills it in a view saved there.
 */
final class ListReportsOnScreensTest extends AdminScreenTestCase
{
    /** The permission that runs reports. */
    private const array RUN = ['reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view'];

    /**
     * Each list: its declaration, its page with a filter set, what opens it, the API's list it reads and
     * its report.
     *
     * @return array<string, array{ListDeclaration, string, list<string>, string, string}>
     */
    public static function lists(): array
    {
        return [
            'sessions' => [ManagedSessionList::declaration(), '/admin/sessions?state=draft', ['events.session.view', 'events.sessionPublisher.view'], '/api/v1/sessions', 'managedEventList'],
            'access record' => [AccessRecordList::declaration(), '/admin/access-records?allowed=no', ['access.accessRecord.view', 'access.toolSession.view'], '/api/v1/accessRecords', 'accessRecordList'],
            'tools' => [ToolList::declaration(), '/admin/tools?inService=no', ['access.tool.view'], '/api/v1/tools', 'toolList'],
            'keys' => [IntegrationKeyList::declaration(), '/admin/keys?revoked=no&quiet=yes', ['system.integrationKey.view'], '/api/v1/integrationKeys', 'integrationKeyList'],
            'storage' => [StorageAtTheStoreList::declaration(), '/admin/billing-switch/storage?state=active', ['money.billerSwitch.view', 'members.itemWaitlistEntry.view', 'members.recurringItem.view', 'members.membership.view', 'members.freeMonthGrant.view'], '/api/v1/recurringItems', 'recurringItemList'],
            'certifications' => [CertificationList::declaration(), '/admin/certifications?search=laser&requiredToEnter=yes', ['certifications.certification.view'], '/api/v1/certifications', 'certificationList'],
            'programs' => [ProgramList::declaration(), '/admin/programs?search=laser&needsMoreInstructors=yes', ['events.program.view'], '/api/v1/programs', 'programList'],
        ];
    }

    /**
     * @param  ListDeclaration  $declaration  The list's declaration.
     * @param  string  $page  Its page, with a filter set.
     * @param  list<string>  $opens  The permissions that open it.
     * @param  string  $listPath  The API's list it reads.
     * @param  string  $report  Its report's key.
     */
    #[DataProvider('lists')]
    public function test_each_list_registers_its_report_and_draws_views_and_no_export(ListDeclaration $declaration, string $page, array $opens, string $listPath, string $report): void
    {
        $this->assertEquals($declaration, app(ListRegistry::class)->named($declaration->routeName, $declaration->operation));
        $this->assertSame($report, $declaration->report);
        $this->signInHolding([...$opens, ...self::RUN, 'reports.reportRun.exportPersonalData']);
        $this->api->fallback('GET', $listPath, 200, A::list([]));

        $html = (string) $this->get($page)->assertOk()->getContent();

        $this->assertSame([['reportKey' => $report, 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'Views reads the saved views of the list\'s report.');
        $this->assertStringContainsString('data-testid="views"', $html);
        $this->assertStringContainsString('data-testid="saveAsNewView"', $html);
        $this->assertStringNotContainsString('data-testid="exportForm"', $html, 'No list is exported from its page.');
        $this->assertStringNotContainsString('/export"', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/reports'), 'The catalogue of reports is not read for the list.');
    }

    public function test_a_view_saved_on_the_storage_list_keeps_who_bills_it_whatever_the_address_says(): void
    {
        $this->signInHolding(['money.billerSwitch.view', 'members.itemWaitlistEntry.view', 'members.recurringItem.view', 'members.membership.view', 'members.freeMonthGrant.view', ...self::RUN]);
        $this->api->fallback('GET', '/api/v1/recurringItems', 200, A::list([]));

        $html = (string) $this->get('/admin/billing-switch/storage?included=yes&billedBy=here')->assertOk()->getContent();

        $this->assertSame([['included' => 'true', 'billedBy' => 'importSource', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/recurringItems'), 'query'), 'The page lists the storage the store bills alone.');
        $this->assertSame(1, preg_match('#href="http://localhost/admin/list-views/new\?'.ListUrl::FIELD.'=([^"]+)"[^>]*data-testid="saveAsNewView"#', $html, $save), 'Save as new view carries the list\'s address.');
        parse_str((string) parse_url(urldecode(html_entity_decode($save[1] ?? '')), PHP_URL_QUERY), $kept);
        $this->assertSame(['included' => 'yes', 'billedBy' => 'importSource'], $kept, 'A view saved here keeps who bills it.');
        $this->assertStringNotContainsString('data-testid="pill-billedBy"', $html, 'Who bills it has no pill.');
    }

    public function test_a_view_saved_on_the_people_list_sends_each_filter_on_a_program_and_a_coming_registration(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'certifications.certificationHolding.view', 'events.sessionPurchase.view', 'events.registration.view', 'events.sessionWaitlistEntry.view', ...self::RUN]);
        $program = A::id('programOne');
        $url = '/admin/people?registeredForProgramId='.$program.'&notCompletedProgramId='.$program.'&hasComingRegistration=yes';
        $parameters = ['registeredForProgramId' => $program, 'notCompletedProgramId' => $program, 'hasComingRegistration' => 'true'];
        $this->api->respond('POST', '/api/v1/savedViews', 201, [
            'id' => A::id('viewOne'), 'etag' => '"r84fe720a95b01122194fced796bbc777"', 'reportKey' => 'peopleList', 'name' => 'Waiting', 'groupBy' => null,
            'parameters' => $parameters, 'sort' => null, 'shared' => false, 'madeBy' => null, 'yours' => ['mayChange' => true, 'mayRemove' => true],
            'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ]);

        $this->post('/admin/list-views', ['name' => 'Waiting', 'from' => $url, 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('http://localhost'.$url.'&view='.A::id('viewOne'));

        $this->assertSame(['reportKey' => 'peopleList', 'name' => 'Waiting', 'shared' => false, 'parameters' => $parameters], $this->api->callsTo('POST', '/api/v1/savedViews')[0]['body'], 'The report takes them by the same names.');
    }
}
