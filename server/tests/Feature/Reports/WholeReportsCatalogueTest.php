<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\CourseFixture;

/**
 * The catalogue of reports lists exactly those its caller may run (docs/design.md REP-7, listReports):
 * a report of every record is left out for a caller who holds its permission for some records alone, as
 * the run refuses it, so a list's Export can be drawn disabled from the catalogue. A steward of one area
 * is not listed the tools, the access record, the certification holdings or the certifications, an
 * instructor for one course not the certification holdings, and a member not the courses, though each lists
 * its own of them, and an admin who holds each permission for every record is listed each.
 */
final class WholeReportsCatalogueTest extends ReportsTestCase
{
    /** The reports of every record that a holder kept to some records may not run. */
    private const array WHOLE = ['toolList', 'accessRecordList', 'certificationHoldingList'];

    public function test_a_report_of_every_record_is_left_out_for_a_caller_who_holds_its_permission_for_some_records_alone(): void
    {
        [, $keeper] = $this->signedIn([Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);
        $area = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $keeper)->assertStatus(201)->json('id');
        $this->app->forgetInstance(CreateAreaRequest::class);
        $course = $this->app->make(CourseFixture::class)->forMembers()->public_id;
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessToolView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationView, Permission::EventsCourseView]);
        $holder = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        [, $memberHeaders] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $holder);

        $stewardHeaders = $this->limited([Area::Access, Area::Certifications], HoldingLimitType::Area, $area);
        $instructorHeaders = $this->limited([Area::Certifications], HoldingLimitType::Course, $course);
        $this->callOperation('GET', '/api/v1/tools', null, $stewardHeaders)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/certificationHoldings', null, $instructorHeaders)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/certifications', null, $stewardHeaders)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/courses', null, $memberHeaders)->assertStatus(200);

        $steward = $this->catalogue($stewardHeaders);
        $instructor = $this->catalogue($instructorHeaders);

        $this->assertSame([], array_values(array_intersect(self::WHOLE, $steward)), 'A steward of one area is listed none of them.');
        $this->assertNotContains('certificationHoldingList', $instructor, 'An instructor for one course is not listed the holdings.');
        $this->assertNotContains('certificationList', $steward, 'A steward of one area is not listed the certifications.');
        $this->assertNotContains('courseList', $this->catalogue($memberHeaders), 'A member, who reads the courses of their own audience, is not listed the courses.');
        $everything = $this->catalogue($admin);
        $this->assertSame(self::WHOLE, array_values(array_intersect(self::WHOLE, $everything)), 'An admin who holds each for every record is listed each.');
        $this->assertContains('certificationList', $everything);
        $this->assertContains('courseList', $everything);
    }

    /**
     * The keys the catalogue lists to a caller.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function catalogue(array $as): array
    {
        return array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $as)->assertStatus(200)->json('items'), 'key');
    }

    /**
     * A person signed in who runs reports everywhere, and views the areas of the catalogue given for one
     * record alone.
     *
     * @param  list<Area>  $viewed  The areas of the catalogue they view.
     * @param  HoldingLimitType  $type  The type of the one record.
     * @param  string  $recordId  The record's id.
     * @return array<string, string>
     */
    private function limited(array $viewed, HoldingLimitType $type, string $recordId): array
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = in_array($area, $viewed, true) ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit($type, $recordId)));

        return $headers;
    }
}
