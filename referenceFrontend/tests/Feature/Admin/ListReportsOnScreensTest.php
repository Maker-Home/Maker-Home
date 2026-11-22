<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\AccessRecords\AccessRecordList;
use App\Http\Controllers\Admin\BillingSwitch\StorageAtTheStoreList;
use App\Http\Controllers\Admin\Certifications\CertificationList;
use App\Http\Controllers\Admin\Courses\CourseList;
use App\Http\Controllers\Admin\Events\EventList;
use App\Http\Controllers\Admin\Keys\IntegrationKeyList;
use App\Http\Controllers\Admin\Places\ToolList;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\RunnableReports;
use App\Support\Kit\NoPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Views and Export on the lists whose report the server has (docs/design.md REP-3, ADM-1, REP-7): the
 * admin's events, the access record, the tools, the integration keys, the storage billed at the store, the
 * certifications and the courses, each through the whole frontend with the API faked. Each registers its declaration with its report; for
 * a person who may run reports the bar's Views holds the saved views of that report with Save as new
 * view, and Export in the header runs the report with the list's filters as its parameters, by the same
 * names; for one who may not, Export is drawn disabled, never left out. Whether Export may be pressed is
 * what the API's catalogue of the reports the person may run says: drawn disabled, with no form, where it
 * leaves the report out (a steward kept to some areas), and drawn as the permission alone says where the
 * catalogue is refused; the catalogue is not read for a person who may not run reports, and is read once
 * in a request. A refusal of Export is drawn above the bar. A view saved on the list of people keeps its
 * course, whether it was completed and a coming registration. The storage the page fixes to the store keeps who bills it in a view saved there and in
 * Export.
 */
final class ListReportsOnScreensTest extends AdminScreenTestCase
{
    /** The permission that runs reports. */
    private const string RUN = 'reports.report.run';

    /**
     * Each list: its declaration, its page with a filter set, what opens it, the API's list it reads,
     * its report, and the report's parameters Export sends.
     *
     * @return array<string, array{ListDeclaration, string, list<string>, string, string, array<string, string>}>
     */
    public static function lists(): array
    {
        return [
            'events' => [EventList::declaration(), '/admin/events?state=draft', ['events.event.viewAll'], '/api/v1/events', 'managedEventList', ['state' => 'draft']],
            'access record' => [AccessRecordList::declaration(), '/admin/accessRecords?allowed=no', ['access.record.view'], '/api/v1/accessRecords', 'accessRecordList', ['allowed' => 'false']],
            'tools' => [ToolList::declaration(), '/admin/tools?inService=no', ['access.tool.view'], '/api/v1/tools', 'toolList', ['inService' => 'false']],
            'keys' => [IntegrationKeyList::declaration(), '/admin/keys?revoked=no&quiet=yes', ['system.integrationKey.view'], '/api/v1/integrationKeys', 'integrationKeyList', ['revoked' => 'false', 'quiet' => 'true']],
            'storage' => [StorageAtTheStoreList::declaration(), '/admin/billingSwitch/storage?state=active', ['money.switch.view', 'members.recurringItem.list', 'members.membership.view'], '/api/v1/recurringItems', 'recurringItemList', ['state' => 'active', 'billedBy' => 'importSource']],
            'certifications' => [CertificationList::declaration(), '/admin/certifications?search=laser&requiredToEnter=yes', ['certifications.certification.view'], '/api/v1/certifications', 'certificationList', ['search' => 'laser', 'requiredToEnter' => 'true']],
            'courses' => [CourseList::declaration(), '/admin/courses?search=laser&needsMoreInstructors=yes', ['events.course.view'], '/api/v1/courses', 'courseList', ['search' => 'laser', 'needsMoreInstructors' => 'true']],
        ];
    }

    /**
     * @param  ListDeclaration  $declaration  The list's declaration.
     * @param  string  $page  Its page, with a filter set.
     * @param  list<string>  $opens  The permissions that open it.
     * @param  string  $listPath  The API's list it reads.
     * @param  string  $report  Its report's key.
     * @param  array<string, string>  $parameters  The report's parameters Export sends.
     */
    #[DataProvider('lists')]
    public function test_each_list_registers_its_report_and_draws_views_and_export_with_its_filters(ListDeclaration $declaration, string $page, array $opens, string $listPath, string $report, array $parameters): void
    {
        $this->assertEquals($declaration, app(ListRegistry::class)->named($declaration->routeName));
        $this->assertSame($report, $declaration->report);
        $this->signInHolding([...$opens, self::RUN]);
        $this->api->fallback('GET', $listPath, 200, A::list([]));
        $this->api->answer('GET', '/api/v1/reports', 200, ['items' => [self::report('otherList'), self::report($report)]]);

        $html = (string) $this->get($page)->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/reports'), 'Export asks the catalogue of the reports the person may run, once.');
        $this->assertSame([['reportKey' => $report, 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'Views reads the saved views of the list\'s report.');
        $this->assertStringContainsString('data-testid="views"', $html);
        $this->assertStringContainsString('data-testid="saveAsNewView"', $html);
        $export = self::between($html, '<form method="post" action="http://localhost/admin/reports/'.$report.'/export"', '</form>');
        $this->assertLessThan(strpos($html, 'data-testid="listBar"'), strpos($html, 'reports/'.$report.'/export'), 'Export is in the page\'s header, over the bar.');
        preg_match_all('#<input type="hidden" name="parameters\[([A-Za-z]+)\]" value="([^"]*)">#', $export, $sent);
        $this->assertEquals($parameters, array_combine($sent[1], $sent[2]), 'Export sends the list\'s filters as the report\'s parameters, by the same names.');
        $path = (string) parse_url($page, PHP_URL_PATH);
        $this->assertStringContainsString('<input type="hidden" name="list" value="'.$path.'">', $export);
    }

    /**
     * @param  ListDeclaration  $declaration  The list's declaration.
     * @param  string  $page  Its page, with a filter set.
     * @param  list<string>  $opens  The permissions that open it.
     * @param  string  $listPath  The API's list it reads.
     * @param  string  $report  Its report's key.
     * @param  array<string, string>  $parameters  The report's parameters Export sends.
     */
    #[DataProvider('lists')]
    public function test_export_is_drawn_disabled_for_a_person_who_may_not_run_reports(ListDeclaration $declaration, string $page, array $opens, string $listPath, string $report, array $parameters): void
    {
        $this->signInHolding($opens);
        $this->api->fallback('GET', $listPath, 200, A::list([]));

        $html = (string) $this->get($page)->assertOk()->getContent();

        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="exportForm">Export', $html);
        $this->assertStringNotContainsString('action="http://localhost/admin/reports/'.$report.'/export"', $html);
        $this->assertStringContainsString('data-testid="saveAsNewView"', $html, 'Every person who may open the list keeps views of it.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/reports'), 'The catalogue is not read for a person who may not run reports.');
    }

    /**
     * @param  ListDeclaration  $declaration  The list's declaration.
     * @param  string  $page  Its page, with a filter set.
     * @param  list<string>  $opens  The permissions that open it.
     * @param  string  $listPath  The API's list it reads.
     * @param  string  $report  Its report's key.
     * @param  array<string, string>  $parameters  The report's parameters Export sends.
     */
    #[DataProvider('lists')]
    public function test_export_is_drawn_disabled_with_no_form_where_the_catalogue_leaves_the_report_out(ListDeclaration $declaration, string $page, array $opens, string $listPath, string $report, array $parameters): void
    {
        $this->signInHolding([...$opens, self::RUN]);
        $this->api->fallback('GET', $listPath, 200, A::list([]));
        $this->api->answer('GET', '/api/v1/reports', 200, ['items' => [self::report('otherList')]]);

        $html = (string) $this->get($page)->assertOk()->getContent();

        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="exportForm">Export<span class="visually-hidden">, '.NoPermission::WORDS.'</span>', $html, 'A steward kept to some areas holds the permission to run reports and may not run this one.');
        $this->assertStringNotContainsString('action="http://localhost/admin/reports/'.$report.'/export"', $html);
    }

    public function test_export_is_drawn_as_the_permission_says_where_the_catalogue_is_refused(): void
    {
        $this->signInHolding(['access.tool.view', self::RUN]);
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/reports', 503, A::refusal('unavailable', 'The reports cannot be listed now.'));

        $html = (string) $this->get('/admin/tools')->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/reports'));
        $this->assertStringContainsString('<form method="post" action="http://localhost/admin/reports/toolList/export"', $html, 'A refusal of the export itself is shown above the list.');
    }

    /**
     * The lists whose refusal of Export the page draws above its bar: its page, what opens it, the API's
     * list it reads and its report.
     *
     * @return array<string, array{string, list<string>, string, string}>
     */
    public static function refusedExports(): array
    {
        return [
            'certifications' => ['/admin/certifications', ['certifications.certification.view'], '/api/v1/certifications', 'certificationList'],
            'courses' => ['/admin/courses', ['events.course.view'], '/api/v1/courses', 'courseList'],
        ];
    }

    /**
     * @param  string  $page  The list's page.
     * @param  list<string>  $opens  The permissions that open it.
     * @param  string  $listPath  The API's list it reads.
     * @param  string  $report  Its report's key.
     */
    #[DataProvider('refusedExports')]
    public function test_a_refusal_of_export_is_drawn_above_the_bar(string $page, array $opens, string $listPath, string $report): void
    {
        $this->signInHolding([...$opens, self::RUN]);
        $this->api->answer('POST', '/api/v1/reports/'.$report.'/runs', 403, A::refusal('permissionMissing', 'You don\'t have permission to filter this report by that.'));
        $this->api->fallback('GET', $listPath, 200, A::list([]));

        $this->post('/admin/reports/'.$report.'/export', ['list' => $page])->assertRedirect($page);
        $html = (string) $this->get($page)->assertOk()->getContent();

        $words = strpos($html, 'You don&#039;t have permission to filter this report by that.');
        $this->assertNotFalse($words, 'The page draws the refusal.');
        $this->assertLessThan(strpos($html, 'data-testid="listBar"'), $words, 'The refusal is drawn above the bar.');
    }

    public function test_the_catalogue_is_read_once_in_a_request(): void
    {
        $this->signInHolding([self::RUN]);
        $this->api->answer('GET', '/api/v1/reports', 200, ['items' => [self::report('toolList')]]);
        $runnable = app(RunnableReports::class);

        $this->assertSame([true, false, true], [$runnable->may('toolList'), $runnable->may('accessRecordList'), $runnable->may('toolList')]);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/reports'));
    }

    /**
     * A report of the catalogue, as listReports answers it.
     *
     * @param  string  $key  Its key.
     * @return array<string, mixed>
     */
    private static function report(string $key): array
    {
        return [
            'key' => $key, 'etag' => '"rcac715d86b1553fe2d3e7850b86a938f"', 'name' => 'A list', 'description' => 'The rows of a list.',
            'numbers' => [], 'parameters' => [], 'sorts' => [], 'columns' => [],
            'period' => 'day', 'comparesPeriods' => false, 'permission' => 'reports.report.run', 'holdsPersonalData' => false,
            'heavy' => false, 'rowClass' => 'name', 'pastDayClass' => null,
        ];
    }

    public function test_a_view_saved_on_the_storage_list_keeps_who_bills_it_whatever_the_address_says(): void
    {
        $this->signInHolding(['money.switch.view', 'members.recurringItem.list', 'members.membership.view', self::RUN]);
        $this->api->fallback('GET', '/api/v1/recurringItems', 200, A::list([]));

        $html = (string) $this->get('/admin/billingSwitch/storage?included=yes&billedBy=here')->assertOk()->getContent();

        $this->assertSame([['included' => 'true', 'billedBy' => 'importSource']], array_column($this->api->callsTo('GET', '/api/v1/recurringItems'), 'query'), 'The page lists the storage the store bills alone.');
        $this->assertSame(1, preg_match('#href="http://localhost/admin/listViews/new\?'.ListAddress::FIELD.'=([^"]+)"[^>]*data-testid="saveAsNewView"#', $html, $save), 'Save as new view carries the list\'s address.');
        parse_str((string) parse_url(urldecode(html_entity_decode($save[1] ?? '')), PHP_URL_QUERY), $kept);
        $this->assertSame(['included' => 'yes', 'billedBy' => 'importSource'], $kept, 'A view saved here keeps who bills it.');
        $this->assertStringNotContainsString('data-testid="pill-billedBy"', $html, 'Who bills it has no pill.');
    }

    public function test_a_view_saved_on_the_people_list_sends_each_filter_on_a_course_and_a_coming_registration(): void
    {
        $this->signInHolding(['members.person.list', 'members.person.view', 'certifications.holding.view', 'events.registration.viewAll', self::RUN]);
        $course = A::id('courseOne');
        $address = '/admin/people?registeredForCourseId='.$course.'&notCompletedCourseId='.$course.'&hasComingRegistration=yes';
        $parameters = ['registeredForCourseId' => $course, 'notCompletedCourseId' => $course, 'hasComingRegistration' => 'true'];
        $this->api->answer('POST', '/api/v1/savedViews', 201, [
            'id' => A::id('viewOne'), 'etag' => '"r84fe720a95b01122194fced796bbc777"', 'reportKey' => 'peopleList', 'name' => 'Waiting', 'groupBy' => null,
            'parameters' => $parameters, 'sort' => null, 'shared' => false, 'madeBy' => null, 'yours' => ['mayChange' => true],
            'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ]);

        $this->post('/admin/listViews', ['name' => 'Waiting', 'from' => $address, 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('http://localhost'.$address.'&view='.A::id('viewOne'));

        $this->assertSame(['reportKey' => 'peopleList', 'name' => 'Waiting', 'shared' => false, 'parameters' => $parameters], $this->api->callsTo('POST', '/api/v1/savedViews')[0]['body'], 'The report takes them by the same names.');
    }

    /**
     * The part of a page from one text up to the next of another.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
