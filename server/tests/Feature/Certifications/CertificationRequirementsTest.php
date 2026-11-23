<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Http\Requests\Areas\SetAreaRequirementsRequest;
use App\Http\Requests\Tools\SetToolRequirementsRequest;
use App\Models\Areas\AreaCertification;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCheckFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * What tools and areas require, and the decider's certification step at a reader (docs/design.md CERT-2,
 * CERT-6, CERT-9, CERT-10, ACC-2 step 7, ACC-3, ACC-29, MEM-5, SEC-59): a tool's list and an area's are
 * set whole behind a recent reauthentication, each certification once and ten at most, one not found or
 * deleted refused; a certification's read names the tools and areas that require it, those the caller may
 * see; a tool's read names what it and the areas above it require and, to a person, what it
 * is to them; a certification still required is not deleted; and at a reader a member without the one the
 * building marks as required is refused as not certified until it is granted, and again once it is
 * revoked, whatever role they hold, the reader naming that certification where its name fits and saying
 * not certified for a tool's own.
 */
final class CertificationRequirementsTest extends CertificationsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(BadgeEnrollments::class);
    }

    /**
     * Call an operation, forgetting this test's form requests after it.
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
        foreach ([SetToolRequirementsRequest::class, SetAreaRequirementsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_a_tools_list_is_set_whole_behind_a_recent_reauthentication_and_its_read_shows_what_the_areas_above_require(): void
    {
        $admin = $this->keeper();
        [$building, $shop] = $this->chain($admin['headers'], 2);
        $tool = $this->tool($admin['headers'], $shop);
        $saw = $this->certification($admin['headers'], ['name' => 'B saw']);
        $safety = $this->certification($admin['headers'], ['name' => 'A safety']);
        $orientation = $this->certification($admin['headers'], ['name' => 'Door walk-through']);

        $this->reauthentications->given = false;
        $this->requireOnTool($admin['headers'], $tool, [$saw])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->requireOnTool($admin['headers'], $tool, [$saw, $safety])->assertStatus(200)->assertJsonPath('certifications.0.certification.id', $safety);
        $this->requireOnArea($admin['headers'], $building, [[$orientation, true]])->assertStatus(200)->assertJsonPath('certifications', [['certification' => ['id' => $orientation, 'name' => 'Door walk-through'], 'required' => true, 'area' => null]]);
        $this->requireOnArea($admin['headers'], $shop, [[$safety, false]])->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([[$safety, true, null], [$saw, true, null], [$orientation, true, $building]], self::requirements($read));
        $this->assertSame([[$safety, false, null], [$orientation, true, $building]], self::requirements($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->assertStatus(200)), 'An area\'s own, marked or not, then what is required above it.');
        $this->assertArrayNotHasKey('certifications', (array) $this->callOperation('GET', '/api/v1/tools?areaId='.$shop, headers: $admin['headers'])->assertStatus(200)->json('items.0'), 'A row leaves it out.');

        $this->requireOnTool($admin['headers'], $tool, [$saw])->assertStatus(200);
        $this->assertSame([$this->key($saw)], $this->stored(ToolCertification::class)->where('tool_id', $this->toolKey($tool))->pluck('certification_id')->all(), 'The list sent replaces the one before.');
        $this->requireOnTool($admin['headers'], $tool, [])->assertStatus(200);
        $this->assertSame(0, $this->stored(ToolCertification::class)->where('tool_id', $this->toolKey($tool))->count());
    }

    public function test_a_certification_not_found_deleted_or_named_twice_an_eleventh_an_undeclared_field_and_a_caller_outside_are_refused(): void
    {
        $admin = $this->keeper();
        [$building, $shop] = $this->chain($admin['headers'], 2);
        $tool = $this->tool($admin['headers'], $shop);
        $elsewhere = $this->tool($admin['headers'], $building);
        $one = $this->certification($admin['headers']);
        $deleted = $this->certification($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted, headers: $admin['headers'])->assertStatus(200);
        $many = [];
        for ($i = 0; $i < 11; $i++) {
            $many[] = $this->ids->next()->value;
        }

        $this->requireOnTool($admin['headers'], $tool, [$this->ids->next()->value])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['certificationIds.0']]]);
        $this->requireOnTool($admin['headers'], $tool, [$one, $deleted])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['certificationIds.1']]]);
        $this->requireOnArea($admin['headers'], $shop, [[$deleted, true]])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['certifications.0.certificationId']]]);
        $this->requireOnTool($admin['headers'], $tool, [$one, $one])->assertStatus(400);
        $this->requireOnArea($admin['headers'], $shop, [[$one, true], [$one, false]])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['certifications']]]);
        $this->requireOnTool($admin['headers'], $tool, $many)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['certificationIds']]]);
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$tool.'/requirements', ['certificationIds' => [], 'required' => true], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['required']]]);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$shop.'/requirements', ['certifications' => [['certificationId' => $one]]], $admin['headers'])->assertStatus(400);
        $this->assertSame(0, $this->stored(ToolCertification::class)->where('tool_id', $this->toolKey($tool))->count(), 'Nothing refused is kept.');

        $steward = $this->steward($shop);
        $this->requireOnTool($steward['headers'], $tool, [$one])->assertStatus(200);
        $nobody = $this->requireOnTool($steward['headers'], $this->ids->next()->value, [$one])->assertStatus(404)->json('error');
        $this->assertSame($nobody, $this->requireOnTool($steward['headers'], $elsewhere, [$one])->assertStatus(404)->json('error'), 'A tool outside the steward\'s area is answered as none.');
        $this->assertSame($nobody, $this->requireOnArea($steward['headers'], $building, [[$one, true]])->assertStatus(404)->json('error'));
        $member = $this->signedInMember();
        $this->requireOnTool($member['headers'], $tool, [$one])->assertStatus(403)->assertJsonPath('error.permission', 'access.tool.manage');

        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$elsewhere, headers: $admin['headers'])->assertStatus(200);
        $this->requireOnTool($admin['headers'], $elsewhere, [$one])->assertStatus(404);
    }

    public function test_a_certification_a_tool_or_an_area_still_requires_is_not_deleted(): void
    {
        $admin = $this->keeper();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $id = $this->certification($admin['headers']);
        $this->requireOnTool($admin['headers'], $tool, [$id])->assertStatus(200);
        $this->requireOnArea($admin['headers'], $area, [[$id, false]])->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->requireOnTool($admin['headers'], $tool, [])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->requireOnArea($admin['headers'], $area, [])->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200);
        $this->assertNotNull($this->stored(Certification::class)->where('public_id', $id)->value('retired_at'));
        $this->assertSame(0, $this->stored(AreaCertification::class)->where('certification_id', $this->key($id))->count());
    }

    public function test_a_certification_required_only_by_retired_tools_and_areas_is_deleted(): void
    {
        $admin = $this->keeper();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $id = $this->certification($admin['headers']);
        $this->requireOnTool($admin['headers'], $tool, [$id])->assertStatus(200);
        $this->requireOnArea($admin['headers'], $area, [[$id, true]])->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$area, headers: $admin['headers'])->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200);
        $this->assertNotNull($this->stored(Certification::class)->where('public_id', $id)->value('retired_at'));
    }

    public function test_a_certifications_read_names_the_tools_and_areas_that_require_it_by_name_leaving_out_those_the_caller_may_not_see(): void
    {
        $admin = $this->keeper();
        [$building, $shop] = $this->chain($admin['headers'], 2);
        $id = $this->certification($admin['headers']);
        $this->assertSame(['tools' => [], 'areas' => [], 'courses' => []], ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200)->json('requiredBy')), 'Nothing requires it yet.');
        $suffix = $this->ids->next()->value;
        $tools = [];
        foreach ([['B saw '.$suffix, $shop], ['A lathe '.$suffix, $shop], ['Door tool '.$suffix, $building], ['Loose tool '.$suffix, null], ['Old tool '.$suffix, $shop]] as [$name, $areaId]) {
            $tools[] = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => $name, 'areaId' => $areaId], $admin['headers'])->assertStatus(201)->json('id');
            $this->requireOnTool($admin['headers'], $tools[array_key_last($tools)], [$id])->assertStatus(200);
        }
        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$tools[4], headers: $admin['headers'])->assertStatus(200);
        $this->requireOnArea($admin['headers'], $building, [[$id, true]])->assertStatus(200);
        $this->requireOnArea($admin['headers'], $shop, [[$id, false]])->assertStatus(200);
        $names = static fn (TestResponse $read, string $field): array => array_map(static fn (array $line): string => (string) $line['id'], (array) $read->json('requiredBy.'.$field));

        $everything = $this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([$tools[1], $tools[0], $tools[2], $tools[3]], $names($everything, 'tools'), 'By name, a retired tool left out.');
        $areaNames = array_map(static fn (array $line): string => (string) $line['name'], (array) $everything->json('requiredBy.areas'));
        // The areas' names end in ids made at random, and the database orders names without regard to case,
        // so the order expected is worked out the same way and not by the bytes.
        $sorted = $areaNames;
        usort($sorted, strcasecmp(...));
        $this->assertEqualsCanonicalizing([$building, $shop], $names($everything, 'areas'));
        $this->assertSame($sorted, $areaNames, 'The areas by name.');
        $this->assertArrayNotHasKey('requiredBy', (array) $this->callOperation('GET', '/api/v1/certifications', headers: $admin['headers'])->assertStatus(200)->json('items.0'), 'A row leaves it out.');

        $signedIn = $this->callers->admin();
        $roles = $this->app->make(RoleService::class);
        $grants = $this->app->make(RoleGrantService::class);
        foreach ([[CatalogueArea::Certifications, null], [CatalogueArea::Access, new HoldingLimit(HoldingLimitType::Area, $shop)]] as [$kept, $limit]) {
            $levels = [];
            foreach (CatalogueArea::cases() as $area) {
                $levels[$area->value] = $area === $kept ? Level::View : Level::None;
            }
            $role = $roles->create(new RoleDefinition('Viewer '.$this->ids->next()->value, new AreaLevels($levels), []));
            $this->assertInstanceOf(RoleGrant::class, $grants->give($signedIn['person'], $role, null, ActedBy::system(), $limit));
        }
        $inShop = $this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $signedIn['headers'])->assertStatus(200);
        $this->assertSame([[$tools[1], $tools[0]], [$shop]], [$names($inShop, 'tools'), $names($inShop, 'areas')], 'A tool or an area outside the shop, and a tool in no area, are left out.');
    }

    public function test_a_member_reads_a_tool_with_what_it_would_take_to_use_it_and_a_lapsed_person_reads_none(): void
    {
        $admin = $this->keeper();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $course = $this->course();
        $id = $this->certification($admin['headers'], ['name' => 'Engraver', 'courseId' => $course]);
        $this->requireOnTool($admin['headers'], $tool, [$id])->assertStatus(200);
        $member = $this->signedInMember();

        $read = $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $member['headers'])->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertArrayNotHasKey('hardware', (array) $read->json(), 'A member sees a tool without its hardware.');
        $this->assertSame([false, ['certificationMissing']], [$read->json('yours.allowed'), $read->json('yours.reasons')]);
        $this->assertSame([$id, $course], [$read->json('yours.missing.0.certifications.0.id'), $read->json('yours.missing.0.course.id')]);
        $this->assertStringStartsWith('You need the Engraver certification. Take ', (string) $read->json('yours.missing.0.message'));

        $this->grant($admin['headers'], $member['person'], $id)->assertStatus(200);
        $allowed = $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $member['headers'])->assertStatus(200);
        $this->assertSame([true, [], []], [$allowed->json('yours.allowed'), $allowed->json('yours.reasons'), $allowed->json('yours.missing')]);

        $key = $this->makeKey($this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Access->value => Level::View])['headers'], ['access.tool.view']);
        $byKey = $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $this->withKey($key['key']))->assertStatus(200);
        $this->assertSame([$tool, false], [$byKey->json('id'), array_key_exists('yours', (array) $byKey->json())], 'A key reads the tool, with nothing that is a person\'s.');

        $lapsed = $this->callers->signedIn($this->app->make(AccessCheckFixture::class)->lapsed());
        $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $lapsed['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'access.tool.view');
    }

    public function test_at_a_reader_a_member_without_what_the_building_requires_is_refused_until_granted_and_again_once_revoked_whatever_role_they_hold(): void
    {
        $admin = $this->keeper();
        $building = $this->area($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $building)->assertStatus(200);
        $orientation = $this->certification($admin['headers'], ['name' => 'Door walk-through']);
        $member = $this->app->make(AccessCheckFixture::class)->inGoodStanding();
        $this->keeper($member);
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $scan = fn (): TestResponse => $this->callOperation('POST', '/api/v1/access/check', ['credential' => $phone->code($member->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1), 'action' => 'start'], $this->withKey($reader['key']))->assertStatus(200);

        $this->assertTrue($scan()->json('allowed'), 'Nothing required yet.');
        $this->travel(20)->seconds();
        $this->requireOnArea($admin['headers'], $building, [[$orientation, true]])->assertStatus(200);
        $refused = $scan();
        $this->assertSame([false, 'certificationMissing', 'Not certified', 'Door walk-through'], [$refused->json('allowed'), $refused->json('reason'), $refused->json('line1'), $refused->json('line2')], 'Refused, though they hold every role there is; its name and " needed" would not fit a line.');

        $holding = (string) $this->grant($admin['headers'], $member, $orientation)->assertStatus(200)->json('id');
        $this->travel(20)->seconds();
        $allowed = $scan();
        $this->assertSame([true, 'Go ahead'], [$allowed->json('allowed'), $allowed->json('line2')]);

        $this->callOperationFromRead('PUT', '/api/v1/certificationHoldings/'.$holding.'/revocation', ['reason' => 'Left the doors propped open.'], $admin['headers'])->assertStatus(200);
        $this->travel(20)->seconds();
        $this->assertSame('certificationMissing', $scan()->json('reason'), 'A revocation stops it at the next check (CERT-9).');
    }

    public function test_a_reader_names_the_certification_the_building_requires_and_says_not_certified_for_a_tools_own(): void
    {
        $admin = $this->keeper();
        $building = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $building);
        $door = $this->reader($admin['headers']);
        $bench = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $door['id'], 'area', $building)->assertStatus(200);
        $this->locate($admin['headers'], $bench['id'], 'tool', $tool)->assertStatus(200);
        $required = $this->certification($admin['headers'], ['name' => 'Walk-through']);
        $own = $this->certification($admin['headers'], ['name' => 'Lathe basics']);
        $this->requireOnArea($admin['headers'], $building, [[$required, true]])->assertStatus(200);
        $this->requireOnTool($admin['headers'], $tool, [$own])->assertStatus(200);
        $member = $this->app->make(AccessCheckFixture::class)->inGoodStanding();
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $scan = function (array $reader) use ($phone, $member, $enrollment): TestResponse {
            $this->travel(20)->seconds();

            return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $phone->code($member->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1), 'action' => 'start'], $this->withKey($reader['key']))->assertStatus(200);
        };
        $seen = static fn (TestResponse $answer): array => [$answer->json('allowed'), $answer->json('reason'), $answer->json('line1'), $answer->json('line2')];

        $this->assertSame([false, 'certificationMissing', 'Walk-through needed', 'Walk-through'], $seen($scan($door)), 'The building\'s required one, by its own name.');
        $this->assertSame([false, 'certificationMissing', 'Walk-through needed', 'Walk-through'], $seen($scan($bench)), 'At the tool the building\'s required one comes first.');

        $this->grant($admin['headers'], $member, $required)->assertStatus(200);
        $this->assertTrue($scan($door)->json('allowed'));
        $this->assertSame([false, 'certificationMissing', 'Not certified', 'Lathe basics'], $seen($scan($bench)), 'A tool\'s own keeps its words.');
    }

    public function test_at_a_shops_reader_a_holder_of_any_certification_attached_inside_it_comes_in_and_a_retired_tools_counts_for_nothing(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $room);
        $old = $this->tool($admin['headers'], $room);
        $reader = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);
        $onTool = $this->certification($admin['headers']);
        $onRoom = $this->certification($admin['headers']);
        $onOld = $this->certification($admin['headers']);
        $this->requireOnTool($admin['headers'], $tool, [$onTool])->assertStatus(200);
        $this->requireOnTool($admin['headers'], $old, [$onOld])->assertStatus(200);
        $this->requireOnArea($admin['headers'], $room, [[$onRoom, false]])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$old, headers: $admin['headers'])->assertStatus(200);
        $shopName = (string) $this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('name');
        $member = $this->app->make(AccessCheckFixture::class)->inGoodStanding();
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $scan = function () use ($phone, $member, $enrollment, $reader): TestResponse {
            $this->travel(20)->seconds();

            return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $phone->code($member->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1), 'action' => 'start'], $this->withKey($reader['key']))->assertStatus(200);
        };

        $this->grant($admin['headers'], $member, $onOld)->assertStatus(200);
        $refused = $scan();
        $this->assertSame([false, 'certificationMissing', 'Not certified', mb_substr($shopName, 0, 20)], [$refused->json('allowed'), $refused->json('reason'), $refused->json('line1'), $refused->json('line2')], 'A retired tool\'s certification lets nobody in.');
        foreach ([$onRoom, $onTool] as $id) {
            $holding = (string) $this->grant($admin['headers'], $member, $id)->assertStatus(200)->json('id');
            $this->assertTrue($scan()->json('allowed'), 'One attached inside the shop lets its holder in.');
            $this->callOperationFromRead('PUT', '/api/v1/certificationHoldings/'.$holding.'/revocation', ['reason' => 'Granted to try the door.'], $admin['headers'])->assertStatus(200);
        }
        $this->assertFalse($scan()->json('allowed'));
    }

    /**
     * Set what a tool requires.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $toolId  The tool.
     * @param  list<string>  $certificationIds  The certifications.
     * @return TestResponse<Response>
     */
    private function requireOnTool(array $as, string $toolId, array $certificationIds): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/tools/'.$toolId.'/requirements', ['certificationIds' => $certificationIds], $as);
    }

    /**
     * Set what an area requires.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $areaId  The area.
     * @param  list<array{0: string, 1: bool}>  $lines  Each certification and whether it is required.
     * @return TestResponse<Response>
     */
    private function requireOnArea(array $as, string $areaId, array $lines): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/areas/'.$areaId.'/requirements', ['certifications' => array_map(static fn (array $line): array => ['certificationId' => $line[0], 'required' => $line[1]], $lines)], $as);
    }

    /**
     * A member in good standing, signed in, who holds no role.
     *
     * @return array{person: Person, headers: array<string, string>}
     */
    private function signedInMember(): array
    {
        $person = $this->app->make(AccessCheckFixture::class)->inGoodStanding();
        $signedIn = $this->callers->signedIn($person);

        return ['person' => $person, 'headers' => $signedIn['headers']];
    }

    /**
     * A read's requirements, each as its certification's id, whether it is required and the area it comes from.
     *
     * @param  TestResponse<Response>  $read  The read.
     * @return list<array{0: string, 1: bool, 2: ?string}>
     */
    private static function requirements(TestResponse $read): array
    {
        $requirements = $read->json('certifications');

        return array_values(array_map(static fn (array $line): array => [(string) $line['certification']['id'], (bool) $line['required'], isset($line['area']['id']) ? (string) $line['area']['id'] : null], is_array($requirements) ? $requirements : []));
    }

    /**
     * A certification's row key.
     *
     * @param  string  $id  Its id.
     */
    private function key(string $id): int
    {
        return $this->stored(Certification::class)->where('public_id', $id)->firstOrFail()->id;
    }

    /**
     * A tool's row key.
     *
     * @param  string  $id  Its id.
     */
    private function toolKey(string $id): int
    {
        return (int) $this->stored(Tool::class)->where('public_id', $id)->value('id');
    }
}
