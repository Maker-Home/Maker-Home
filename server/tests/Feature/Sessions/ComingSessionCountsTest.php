<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use Database\Fixtures\SessionFixture;

/**
 * How many coming events name each category, as the list of categories gives it (docs/design.md EVT-29,
 * EVT-2): the events every caller sees on the calendar, published, not private, not canceled, of any
 * audience, not yet over, a class counted under its program's categories, each event once
 * however it names a category. A draft, a private session, a canceled one and one that is over are not
 * counted, and every caller is answered the same.
 */
final class ComingSessionCountsTest extends SessionsTestCase
{
    public function test_the_list_of_categories_counts_the_coming_events_every_caller_sees_one_for_members_among_them(): void
    {
        $counted = $this->ground->category('Counted');
        $other = $this->ground->category('Other');
        $empty = $this->ground->category('Empty');
        $area = $this->ground->area();
        $this->sessions->event('Open night', [$counted, $other], SessionFixture::area($area), $this->at(2), ['registration' => SessionRegistration::None]);
        $this->sessions->event('Later open night', [$counted], self::elsewhere(), $this->at(9), ['registration' => SessionRegistration::None]);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $this->sessions->event('A class', [$counted], SessionFixture::area($area), $this->at(4), ['programId' => $program->id]);
        $this->sessions->event('A draft', [$counted], self::elsewhere(), $this->at(3), ['registration' => SessionRegistration::None], publish: false);
        $this->sessions->event('For members', [$counted], self::elsewhere(), $this->at(3), ['audience' => ProgramAudience::Members, 'registration' => SessionRegistration::None]);
        $this->sessions->event('Over by then', [$counted], self::elsewhere(), $this->at(1, 10), ['registration' => SessionRegistration::None]);
        $canceled = $this->sessions->event('Canceled', [$counted], self::elsewhere(), $this->at(5), ['registration' => SessionRegistration::None]);
        [, $admin] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$canceled->public_id.'/cancel', ['reason' => 'Snow.'], $admin)->assertStatus(200);
        $this->travelTo($this->at(1, 14));

        $visitor = $this->counts();

        $this->assertSame([4, 1, 0], [$visitor[$counted->id] ?? null, $visitor[$other->id] ?? null, $visitor[$empty->id] ?? null], 'The open nights, the class and the one for members, each once; not the draft, the one over or the one canceled.');
        $this->assertSame($visitor, $this->counts($admin), 'Every caller is answered the same.');
    }

    /**
     * Each category's count by its id, as the list answers it.
     *
     * @param  array<string, string>  $headers  Who asks; nobody when empty.
     * @return array<string, int>
     */
    private function counts(array $headers = []): array
    {
        $counts = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/categories?limit=200', headers: $headers)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && is_int($item['comingSessionCount'] ?? null)) {
                $counts[$item['id']] = $item['comingSessionCount'];
            }
        }

        return $counts;
    }
}
