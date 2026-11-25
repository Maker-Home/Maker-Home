<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use Illuminate\Support\Facades\DB;

/**
 * The operations of the certifications as admins define them (docs/design.md CERT-1, CERT-6, CERT-7,
 * CERT-12, PRM-5, SEC-10, SEC-17): an admin defines one with the figures it takes by default, reads it,
 * changes it and deletes it, and the trail says who; a new validity period takes effect today; a deleted
 * one is kept and takes no change. An area's steward defines and keeps those managed from their own area
 * and every area inside it, and is answered for any other as for one that does not exist; one managed from
 * no area is a system admin's. An instructor for one course sees those the course grants or refreshes. A
 * field the operation does not declare, a blank name and a course that does not exist are refused, and a
 * repeat with the same idempotency key defines one.
 */
final class CertificationOperationsTest extends CertificationsTestCase
{
    public function test_an_admin_defines_a_certification_with_its_defaults_reads_changes_and_deletes_it(): void
    {
        $admin = $this->keeper();
        $areaId = $this->area($admin['headers']);
        $courseId = $this->course();

        $made = $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Sample saw', 'areaId' => $areaId, 'validityDays' => 365, 'courseId' => $courseId, 'renewalMethods' => ['grant', 'refresherCourse']], $admin['headers']);

        $made->assertStatus(201)->assertJsonPath('name', 'Sample saw')->assertJsonPath('area.id', $areaId)->assertJsonPath('course.id', $courseId)
            ->assertJsonPath('refresherCourse', null)->assertJsonPath('description', '')->assertJsonPath('renewalOpensDays', 60)->assertJsonPath('renewableDaysAfterExpiry', 90)
            ->assertJsonPath('renewalMethods', ['refresherCourse', 'grant'])->assertJsonPath('grantedByHand', true)->assertJsonPath('validityAppliesFrom', null)->assertJsonPath('retiredAt', null);
        $this->assertSame('no-store', $made->headers->get('Cache-Control'));
        $id = (string) $made->json('id');
        $this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('validityDays', 365);
        $entry = DB::table('audit_entries')->where('record_type', 'certification')->where('record_public_id', $id)->sole();
        $this->assertSame([$admin['person']->public_id, 'createCertification', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['description' => 'The guard and the push sticks.', 'grantedByHand' => false, 'refresherCourseId' => $courseId, 'areaId' => null], $admin['headers'])
            ->assertStatus(200)->assertJsonPath('description', 'The guard and the push sticks.')->assertJsonPath('grantedByHand', false)->assertJsonPath('refresherCourse.id', $courseId)
            ->assertJsonPath('area', null)->assertJsonPath('name', 'Sample saw')->assertJsonPath('validityAppliesFrom', null);
        $deleted = $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, headers: $admin['headers']);
        $deleted->assertStatus(200);
        $this->assertNotNull($deleted->json('retiredAt'));
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('retiredAt', $deleted->json('retiredAt'));
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['name' => 'Sample saw 2'], $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('name', 'Sample saw');
    }

    public function test_a_new_validity_period_takes_effect_today_and_the_same_one_changes_nothing(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers'], ['validityDays' => 365]);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['validityDays' => 365], $admin['headers'])->assertStatus(200)->assertJsonPath('validityAppliesFrom', null);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['validityDays' => null], $admin['headers'])->assertStatus(200)->assertJsonPath('validityDays', null)->assertJsonPath('validityAppliesFrom', $this->day());
        $this->travel(3)->days();
        // A token is short-lived, so whoever changes it then signs in again.
        $admin = $this->keeper();
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['validityDays' => 180], $admin['headers'])->assertStatus(200)->assertJsonPath('validityDays', 180)->assertJsonPath('validityAppliesFrom', $this->day());
    }

    public function test_a_steward_keeps_the_certifications_of_their_area_and_inside_it_and_nothing_else(): void
    {
        $admin = $this->keeper();
        [$shop, $room] = $this->chain($admin['headers'], 2);
        $elsewhere = $this->area($admin['headers']);
        $steward = $this->limited(HoldingLimitType::Area, $shop);
        $ours = $this->certification($admin['headers'], ['areaId' => $room]);
        $theirs = $this->certification($admin['headers'], ['areaId' => $elsewhere]);
        $nobodys = $this->certification($admin['headers']);

        $made = $this->certification($steward['headers'], ['areaId' => $shop]);
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Elsewhere', 'areaId' => $elsewhere], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Nowhere'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$ours, ['name' => 'Ours, renamed'], $steward['headers'])->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$ours, ['areaId' => $elsewhere], $steward['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        foreach ([$theirs, $nobodys] as $outside) {
            $this->callOperation('GET', '/api/v1/certifications/'.$outside, headers: $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$outside, ['name' => 'Not theirs'], $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$outside, headers: $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $listed = $this->ids($this->callOperation('GET', '/api/v1/certifications?limit=200', headers: $steward['headers']));

        $this->assertEqualsCanonicalizing([$ours, $made], $listed);
        $this->assertNull($this->stored(Certification::class)->where('public_id', $theirs)->value('retired_at'));
        $this->assertContains($theirs, $this->everyId($admin['headers']));
    }

    public function test_an_instructor_for_a_course_sees_what_it_grants_or_refreshes_and_defines_nothing(): void
    {
        $admin = $this->keeper();
        $course = $this->course();
        $granted = $this->certification($admin['headers'], ['courseId' => $course]);
        $refreshed = $this->certification($admin['headers'], ['refresherCourseId' => $course]);
        $other = $this->certification($admin['headers'], ['courseId' => $this->course()]);
        $instructor = $this->limited(HoldingLimitType::Course, $course, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView]);

        $this->assertEqualsCanonicalizing([$granted, $refreshed], $this->ids($this->callOperation('GET', '/api/v1/certifications?limit=200', headers: $instructor['headers'])));
        $this->callOperation('GET', '/api/v1/certifications/'.$refreshed, headers: $instructor['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/certifications/'.$other, headers: $instructor['headers'])->assertStatus(403);
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Not theirs to define'], $instructor['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certification.create');
    }

    public function test_a_caller_without_the_permission_and_a_personal_token_are_refused(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers']);
        $member = $this->callers->signedIn();

        $this->callOperation('GET', '/api/v1/certifications', headers: $member['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certification.view');
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Refused'], $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/certifications')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_an_undeclared_field_a_blank_name_and_a_course_that_does_not_exist_are_refused_and_a_repeat_defines_one(): void
    {
        $admin = $this->keeper();
        $id = $this->certification($admin['headers']);
        $headers = [...$admin['headers'], 'Idempotency-Key' => 'sample-certification-'.$this->ids->next()->value];
        $name = 'Repeated '.$this->ids->next()->value;

        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Bandsaw', 'state' => 'current'], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, ['name' => ''], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$id, [], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Bandsaw', 'renewalMethods' => ['grant', 'grant']], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields']]);
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Bandsaw', 'validityDays' => 0], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['validityDays']]]);
        $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Bandsaw', 'courseId' => $this->ids->next()->value], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['courseId']]]);
        $first = $this->callOperation('POST', '/api/v1/certifications', ['name' => $name], $headers);
        $second = $this->callOperation('POST', '/api/v1/certifications', ['name' => $name], $headers);

        $this->assertSame([201, $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
        $this->assertSame(1, $this->stored(Certification::class)->where('name', $name)->count());
    }

    /**
     * The ids of every certification, as an admin lists them.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return list<string>
     */
    private function everyId(array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/certifications?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            array_push($ids, ...$this->ids($page));
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }
}
