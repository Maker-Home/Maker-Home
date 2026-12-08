<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\Membership;
use App\ApiClient\PersonReference;
use App\ApiClient\Reference;
use App\ApiClient\Standing;
use App\Support\Portal\StandingWords;
use PHPUnit\Framework\TestCase;

final class StandingWordsTest extends TestCase
{
    public function test_the_newest_membership_that_has_not_ended_is_told(): void
    {
        $ended = self::membership(Standing::Ended, 'endedOne');
        $lapsed = self::membership(Standing::Lapsed, 'lapsedOne');
        $good = self::membership(Standing::Good, 'goodOne');

        $this->assertSame($lapsed, StandingWords::told([$ended, $lapsed, $good]));
    }

    public function test_with_every_membership_ended_the_newest_is_told(): void
    {
        $newest = self::membership(Standing::Ended, 'newestOne');

        $this->assertSame($newest, StandingWords::told([$newest, self::membership(Standing::Ended, 'olderOne')]));
    }

    public function test_none_is_told_for_no_membership(): void
    {
        $this->assertNull(StandingWords::told([]));
        $this->assertSame(StandingWords::NONE, StandingWords::sentence(null));
    }

    public function test_every_standing_has_a_sentence_of_its_own(): void
    {
        $sentences = array_map(static fn (Standing $standing): string => StandingWords::sentence(self::membership($standing, $standing->value)), Standing::cases());

        $this->assertCount(count(Standing::cases()), array_unique($sentences));
        $this->assertNotContains(StandingWords::NONE, $sentences);
    }

    public function test_a_standing_a_newer_server_sends_is_told_as_it_came(): void
    {
        $this->assertStringContainsString('frozen', StandingWords::sentence(self::membership('frozen', 'newOne')));
    }

    /**
     * A membership with a standing.
     *
     * @param  Standing|string  $standing  Its standing, or a value this client does not know.
     * @param  string  $word  Its id's word.
     */
    private static function membership(Standing|string $standing, string $word): Membership
    {
        $moment = new \DateTimeImmutable('now');

        return new Membership(str_pad($word, 22, 'x'), '"r6f96ca44544be5941c670d54a1eaaf04"', new PersonReference(str_pad('person', 22, 'x'), '"r83d65b779d0aaf8d69b301dc102bcbd6"', 'Sample Member', null), new Reference(str_pad('plan', 22, 'x'), '"r2b481bba2b6995cd7f8edb4ec6e6ae19"', 'Sample plan'), null, null, null, null, null, null, null, $standing, false, null, null, null, false, null, null, null, 0, null, null, null, $moment, $moment, null, null);
    }
}
