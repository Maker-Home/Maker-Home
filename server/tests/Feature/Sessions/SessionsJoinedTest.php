<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\SignIn\SignInFactor;
use App\Models\Memberships\Membership;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Sessions\Session;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\People\PostalAddress;
use Database\Fixtures\AreaFixture;
use Tests\ApiTestCase;

/**
 * The first slice of events end to end, on the parts joined (docs/design.md EVT-1, EVT-2, EVT-25,
 * EVT-26, EVT-28, EVT-29, D305): an admin who holds the starting role Events is refused making an area,
 * which whoever manages areas makes; the events admin makes a category and a program, and a class of the
 * program held in the area, all through the API, and publishes it; the public calendar answers it with the
 * names of the area and the category, the address the area takes from the building it is inside, and the
 * program's defaults; the area then refuses a clash, and once retired is offered to no new event and still
 * named on the class. A session for members is shown to a visitor and a member alike, an open night repeated weekly is on
 * the calendar each week, and a private session holds its area and is answered to nobody.
 */
final class SessionsJoinedTest extends SessionsTestCase
{
    /** Makes the areas, as whoever manages areas would. */
    private AreaFixture $areaFixture;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->areaFixture = $this->app->make(AreaFixture::class);
    }

    public function test_an_events_admin_names_an_area_makes_a_category_a_program_and_a_class_of_it_that_the_public_calendar_answers(): void
    {
        $as = $this->sessionsAdmin();
        $currency = $this->money(0)->currency;
        $this->callOperationFromRead('POST', '/api/v1/areas', ['name' => 'Area one'], $this->making($as))->assertStatus(403);
        $building = $this->areaFixture->area('Building', address: new PostalAddress(['1 Sample Street'], 'Sample City', 'FL', '33600', 'US'));
        $area = $this->areaFixture->area('Area one', $building);
        $category = $this->callOperationFromRead('POST', '/api/v1/categories', ['name' => 'Sample category'], $this->making($as))->assertStatus(201);
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', [
            'type' => 'class',
            'name' => 'Make and take class',
            'pricingLevels' => [['memberPrice' => ['amount' => 2000, 'currency' => $currency], 'nonmemberPrice' => ['amount' => 3500, 'currency' => $currency], 'materialsFee' => ['amount' => 1500, 'currency' => $currency]]],
            'lengthSeconds' => 7200,
            'seats' => 8,
            'categoryIds' => [(string) $category->json('id')],
        ], $this->making($as))->assertStatus(201);
        $areaId = $area->id;
        $categoryId = (string) $category->json('id');

        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->json('id').'/sessions', [
            'place' => ['type' => 'area'],
            'startsAt' => self::iso($this->at(3)), 'areas' => [['areaId' => $areaId]],
        ], $this->making($as))->assertStatus(201);
        $sessionId = (string) $made->json('id');
        $this->callOperationFromRead('POST', "/api/v1/sessions/{$sessionId}/publish", null, $as)->assertStatus(422)->assertJsonPath('error.fields', ['instructors' => 'It needs an instructor.']);
        $teacher = $this->people->person();
        $this->onProgramList($this->stored(Session::class)->where('public_id', $sessionId)->firstOrFail(), [$teacher]);
        $this->callOperationFromRead('PUT', "/api/v1/sessions/{$sessionId}/instructors", ['personIds' => [$teacher->public_id]], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', "/api/v1/sessions/{$sessionId}/publish", null, $as)->assertStatus(200)->assertJsonPath('state', 'published');

        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/sessions?'.$this->span($categoryId))->assertStatus(200)->json('items'), static fn (array $item): bool => $item['id'] === $sessionId));
        $this->assertCount(1, $listed);
        $read = $this->callOperation('GET', "/api/v1/sessions/{$sessionId}")->assertStatus(200);
        foreach ([$listed[0], (array) $read->json()] as $answer) {
            $this->assertSame('class', $answer['type']);
            $this->assertSame(['id' => $program->json('id'), 'name' => 'Make and take class'], ApiTestCase::withoutTags($answer['program']));
            $this->assertSame([['id' => $categoryId, 'name' => 'Sample category']], ApiTestCase::withoutTags($answer['categories']));
            $this->assertSame(['id' => $areaId, 'name' => $area->name], ApiTestCase::withoutTags($answer['place']['area']));
            $this->assertSame(['lines' => ['1 Sample Street'], 'city' => 'Sample City', 'region' => 'FL', 'postalCode' => '33600', 'country' => 'US'], ApiTestCase::withoutTags($answer['place']['address']), 'The area takes the building\'s address.');
            $this->assertSame([2000, 3500, 1500], [$answer['pricingLevels'][0]['memberPrice']['amount'], $answer['pricingLevels'][0]['nonmemberPrice']['amount'], $answer['pricingLevels'][0]['materialsFee']['amount']]);
            $this->assertSame(['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], ApiTestCase::withoutTags($answer['seats']));
            $this->assertSame(self::iso($this->at(3, 20)), $answer['endsAt'], 'The class takes the program\'s length.');
        }

        $this->callOperationFromRead('POST', $this->sessionsOf('Another class', [$categoryId]), [
            'place' => ['type' => 'area'],
            'startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 21)), 'areas' => [['areaId' => $areaId]],
        ], $this->making($as))->assertStatus(409)->assertJsonPath('error.code', 'areaClash');

        $this->areaFixture->retireStillNamed($area);
        $this->callOperationFromRead('POST', $this->sessionsOf('In a retired area', [$categoryId]), [
            'place' => ['type' => 'area'],
            'startsAt' => self::iso($this->at(6)), 'endsAt' => self::iso($this->at(6, 21)), 'areas' => [['areaId' => $areaId]],
        ], $this->making($as))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('GET', "/api/v1/sessions/{$sessionId}")->assertStatus(200)->assertJsonPath('place.area.name', $area->name);
    }

    public function test_an_event_for_members_is_shown_to_a_visitor_and_a_member_alike_and_an_open_night_repeated_weekly_is_on_the_calendar_each_week(): void
    {
        $as = $this->sessionsAdmin();
        $categoryId = (string) $this->callOperationFromRead('POST', '/api/v1/categories', ['name' => 'Sample category'], $this->making($as))->assertStatus(201)->json('id');
        $social = $this->published($as, [
            'name' => 'Members social',
            'categoryIds' => [$categoryId],
            'whoCanCome' => ['audience' => 'members', 'ageLines' => []],
            'registration' => 'none',
        ], [
            'place' => ['type' => 'elsewhere', 'words' => 'The parking lot'],
            'startsAt' => self::iso($this->at(2)), 'endsAt' => self::iso($this->at(2, 20)),
        ]);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        $this->assertContains($social, $this->listed($this->span($categoryId)));
        $this->assertContains($social, $this->listed($this->span($categoryId), $member));

        $night = $this->published($as, [
            'name' => 'Open night',
            'categoryIds' => [$categoryId],
            'registration' => 'none',
        ], [
            'place' => ['type' => 'elsewhere', 'words' => 'The front hall'],
            'startsAt' => self::iso($this->at(4)), 'endsAt' => self::iso($this->at(4, 21)),
        ]);
        $repeats = (array) $this->callOperationFromRead('POST', "/api/v1/sessions/{$night}/repeat", ['recurrence' => ['frequency' => 'weekly', 'count' => 4]], $this->making($as))->assertStatus(201)->json('items');
        $nights = [$night, ...array_map(static fn (array $repeat): string => (string) $repeat['id'], $repeats)];

        $visitor = $this->listed($this->span($categoryId));
        $justCome = $this->listed($this->span($categoryId).'&registration=none');
        $days = [];
        foreach ($nights as $id) {
            $this->assertContains($id, $visitor);
            $this->assertContains($id, $justCome);
            $days[] = (string) $this->callOperation('GET', "/api/v1/sessions/{$id}")->assertStatus(200)->json('startsOn');
        }
        $this->assertSame([$this->at(4)->format('Y-m-d'), $this->at(11)->format('Y-m-d'), $this->at(18)->format('Y-m-d'), $this->at(25)->format('Y-m-d')], $days, 'One open night each week.');
        $this->assertContains($social, $justCome, 'A visitor is filtered on it as on any event.');
    }

    public function test_a_private_event_holds_its_area_against_a_class_and_is_answered_to_no_visitor_and_no_member(): void
    {
        $as = $this->sessionsAdmin();
        $areaId = $this->areaFixture->area('Area two')->id;
        $categoryId = (string) $this->callOperationFromRead('POST', '/api/v1/categories', ['name' => 'Sample category'], $this->making($as))->assertStatus(201)->json('id');
        $private = (string) $this->callOperationFromRead('POST', $this->sessionsOf('Private booking', [$categoryId], ['registration' => SessionRegistration::None]), [
            'private' => true,
            'place' => ['type' => 'area'],
            'startsAt' => self::iso($this->at(5)), 'endsAt' => self::iso($this->at(5, 21)), 'areas' => [['areaId' => $areaId]],
        ], $this->making($as))->assertStatus(201)->assertJsonPath('state', 'private')->json('id');

        $this->callOperationFromRead('POST', $this->sessionsOf('A class at that time', [$categoryId]), [
            'place' => ['type' => 'area'],
            'startsAt' => self::iso($this->at(5, 19)), 'endsAt' => self::iso($this->at(5, 20)), 'areas' => [['areaId' => $areaId]],
        ], $this->making($as))->assertStatus(409)->assertJsonPath('error.code', 'areaClash');

        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        foreach ([[], $member] as $headers) {
            $this->assertNotContains($private, $this->listed($this->span($categoryId), $headers));
            $this->callOperation('GET', "/api/v1/sessions/{$private}", headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    /**
     * An admin who holds the starting role Events, signed in with a proven session, and the header that
     * names them.
     *
     * @return array<string, string>
     */
    private function sessionsAdmin(): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $role = $this->stored(Role::class)->where('starting_key', 'events')->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($made['person'], $role, null, ActedBy::system()));

        return $made['headers'];
    }

    /**
     * Headers for a creating call: the caller's, and a fresh idempotency key.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, string>
     */
    private function making(array $as): array
    {
        return [...$as, 'Idempotency-Key' => 'joined-'.self::idempotencyKey()];
    }

    /**
     * Make a program of type event and a session of it, and publish the session, as the admin.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  array<string, mixed>  $program  The program.
     * @param  array<string, mixed>  $body  The session.
     * @return string The session's id.
     */
    private function published(array $as, array $program, array $body): string
    {
        $programId = (string) $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', ...$program], $this->making($as))->assertStatus(201)->json('id');
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/programs/'.$programId.'/sessions', $body, $this->making($as))->assertStatus(201)->json('id');
        $this->callOperationFromRead('POST', "/api/v1/sessions/{$id}/publish", null, $as)->assertStatus(200);

        return $id;
    }
}
