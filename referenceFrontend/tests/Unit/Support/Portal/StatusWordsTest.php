<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\Membership;
use App\ApiClient\MembershipStatus;
use App\ApiClient\PersonReference;
use App\ApiClient\Reference;
use App\Support\Portal\StatusWords;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers;

/**
 * The newest membership that has not ended is told, or the newest where every one ended, every standing has a sentence
 * of its own, and a standing a newer server sends is told as it came.
 */
final class StatusWordsTest extends TestCase
{
    public function test_the_newest_membership_that_has_not_ended_is_told(): void
    {
        $ended = self::membership(MembershipStatus::Ended, 'endedOne');
        $lapsed = self::membership(MembershipStatus::Lapsed, 'lapsedOne');
        $good = self::membership(MembershipStatus::Good, 'goodOne');

        $this->assertSame($lapsed, StatusWords::told([$ended, $lapsed, $good]));
    }

    public function test_with_every_membership_ended_the_newest_is_told(): void
    {
        $newest = self::membership(MembershipStatus::Ended, 'newestOne');

        $this->assertSame($newest, StatusWords::told([$newest, self::membership(MembershipStatus::Ended, 'olderOne')]));
    }

    public function test_none_is_told_for_no_membership(): void
    {
        $this->assertNull(StatusWords::told([]));
        $this->assertSame(StatusWords::NONE, StatusWords::sentence(null));
    }

    public function test_every_standing_has_a_sentence_of_its_own(): void
    {
        $sentences = array_map(static fn (MembershipStatus $standing): string => StatusWords::sentence(self::membership($standing, $standing->value)), MembershipStatus::cases());

        $this->assertCount(count(MembershipStatus::cases()), array_unique($sentences));
        $this->assertNotContains(StatusWords::NONE, $sentences);
    }

    public function test_a_standing_a_newer_server_sends_is_told_as_it_came(): void
    {
        $this->assertStringContainsString('frozen', StatusWords::sentence(self::membership('frozen', 'newOne')));
    }

    /**
     * A membership with a standing.
     *
     * @param  MembershipStatus|string  $standing  Its standing, or a value this client does not know.
     * @param  string  $word  Its id's word.
     */
    private static function membership(MembershipStatus|string $standing, string $word): Membership
    {
        $moment = new \DateTimeImmutable('now');

        return new Membership(ContractAnswers::id($word), '"r6f96ca44544be5941c670d54a1eaaf04"', new PersonReference(ContractAnswers::id('person'), '"r83d65b779d0aaf8d69b301dc102bcbd6"', 'Sample Member', null), new Reference(ContractAnswers::id('plan'), '"r2b481bba2b6995cd7f8edb4ec6e6ae19"', 'Sample plan'), null, null, null, null, null, null, null, $standing, false, null, null, null, false, null, null, null, 0, null, null, $moment, $moment, null, null, null, null, null);
    }
}
