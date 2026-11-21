<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Http\Requests\Courses\ChangeCourseRequest;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\Certifications;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a course grants, set by a manager of certifications limited to an area (docs/design.md CERT-1,
 * CERT-3, PRM-5): one newly named, and one dropped, asks the permission to manage that certification;
 * one the course grants already is kept when sent again and asks nothing more, so the course's form,
 * which sends every tick, works for a manager who sees a certification they may not manage. Only what
 * the change chose to clear is cleared.
 */
final class CourseGrantsByStewardTest extends CertificationsTestCase
{
    public function test_a_steward_names_what_a_course_grants_inside_their_area_alone_and_keeps_one_they_see_but_may_not_manage(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $course = $this->course();
        $seen = $this->certification($admin['headers'], ['areaId' => $elsewhere, 'courseId' => $course]);
        $outside = $this->certification($admin['headers'], ['areaId' => $elsewhere]);
        $ours = $this->certification($admin['headers'], ['areaId' => $shop]);
        $steward = $this->stewardOfCourses($shop);

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['grantedCertificationIds' => [$seen, $outside]], $steward)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['grantedCertificationIds']]]);
        $this->assertNull($this->courseOf($outside), 'One outside the area is not given the course.');

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['grantedCertificationIds' => [$seen, $ours]], $steward)->assertStatus(200)
            ->assertJsonPath('grantedCertifications.*.id', $this->sortedByName([$seen, $ours]));
        $this->assertSame($course, $this->courseOf($ours));
        $this->assertSame($course, $this->courseOf($seen), 'One the course grants already is kept, asking nothing more.');

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['grantedCertificationIds' => []], $steward)->assertStatus(200);
        $this->assertNull($this->courseOf($ours), 'One dropped that the steward manages is cleared.');
        $this->assertSame($course, $this->courseOf($seen), 'One dropped that the steward may not manage stays.');
    }

    public function test_one_the_course_grants_already_and_moved_to_another_course_meanwhile_is_not_moved_back(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $course = $this->course();
        $other = $this->course();
        $seen = $this->certification($admin['headers'], ['areaId' => $elsewhere, 'courseId' => $course]);
        $ours = $this->certification($admin['headers'], ['areaId' => $shop]);
        $steward = $this->stewardOfCourses($shop);
        $seenKey = (int) $this->stored(Certification::class)->where('public_id', $seen)->value('id');
        $otherKey = (int) $this->stored(Course::class)->where('public_id', $other)->value('id');
        // Another admin moves the one the steward may not manage to another course after the steward's list
        // is read and before it is written.
        Events::listen('eloquent.saved: '.Course::class, static function () use ($seenKey, $otherKey): void {
            $moved = (new Certification)->newQuery()->whereKey($seenKey)->sole();
            if ($moved->course_id !== $otherKey) {
                $moved->course_id = $otherKey;
                $moved->save();
            }
        });

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['name' => 'Renamed '.$this->ids->next()->value, 'grantedCertificationIds' => [$seen, $ours]], $steward)->assertStatus(200);

        $this->assertSame($course, $this->courseOf($ours), 'One newly named is written.');
        $this->assertSame($other, $this->courseOf($seen), 'One the steward may not manage is not moved back to the course.');
    }

    public function test_setting_what_a_course_grants_clears_only_what_it_was_told_to(): void
    {
        $admin = $this->keeper();
        $course = $this->course();
        $kept = $this->certification($admin['headers'], ['courseId' => $course]);
        $cleared = $this->certification($admin['headers'], ['courseId' => $course]);
        $courseKey = (int) $this->stored(Course::class)->where('public_id', $course)->value('id');
        $clearedKey = (int) $this->stored(Certification::class)->where('public_id', $cleared)->value('id');

        DB::transaction(fn (): null => $this->app->make(Certifications::class)->setGrantedByCourse($courseKey, [], [$clearedKey]));

        $this->assertNull($this->courseOf($cleared));
        $this->assertSame($course, $this->courseOf($kept), 'One the change did not choose to clear is not read again and cleared.');
    }

    /**
     * Call an operation, as the base class does, forgetting the course's change after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ChangeCourseRequest::class);

        return $response;
    }

    /**
     * The headers of a steward: certifications at manage within one area, and a second role with no limit
     * that manages courses and sees every certification.
     *
     * @param  string  $areaId  The area.
     * @return array<string, string>
     */
    private function stewardOfCourses(string $areaId): array
    {
        $steward = $this->limited(HoldingLimitType::Area, $areaId);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = match ($area) {
                Area::Events => Level::Manage,
                Area::Certifications => Level::View,
                default => Level::None,
            };
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Courses '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($steward['person'], $role, null, ActedBy::system()));

        return $steward['headers'];
    }

    /**
     * The public id of the course that grants a certification now; null for none.
     *
     * @param  string  $certificationId  The certification's id.
     */
    private function courseOf(string $certificationId): ?string
    {
        $key = $this->stored(Certification::class)->where('public_id', $certificationId)->value('course_id');

        return $key === null ? null : (string) $this->stored(Course::class)->whereKey($key)->value('public_id');
    }

    /**
     * Some certifications' ids in the order of their names, as a course answers them.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<string>
     */
    private function sortedByName(array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): string => (string) $id, $this->stored(Certification::class)->whereIn('public_id', $ids)->orderBy('name')->orderBy('id')->pluck('public_id')->all()));
    }
}
