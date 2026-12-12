<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\OutboundResponse;
use PHPUnit\Framework\TestCase;

/**
 * What an announcer is told becomes ids and facts by one rule (docs/design.md section 6.3): a key ending
 * in `Id` is a public id or null, and every other key is a fact; and an answer from a call out succeeds
 * only with a whole answer in the 200s.
 */
final class HookAnnouncementTest extends TestCase
{
    public function test_keys_ending_in_id_are_ids_a_null_one_is_left_out_and_the_rest_are_facts(): void
    {
        $split = HookAnnouncement::split(['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'idCheckId' => null, 'reason' => 'duplicate', 'count' => 2, 'paid' => false, 'note' => null]);

        $this->assertSame(['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd'], $split['ids']);
        $this->assertSame(['reason' => 'duplicate', 'count' => 2, 'paid' => false, 'note' => null], $split['details']);
    }

    public function test_a_key_ending_in_id_that_holds_no_public_id_is_a_bug(): void
    {
        $this->expectException(\LogicException::class);

        HookAnnouncement::split(['personId' => 42]);
    }

    public function test_an_answer_succeeds_only_whole_and_in_the_200s(): void
    {
        $this->assertTrue((new OutboundResponse(200))->succeeded());
        $this->assertTrue((new OutboundResponse(299))->succeeded());
        $this->assertFalse((new OutboundResponse(302))->succeeded());
        $this->assertFalse((new OutboundResponse(500))->succeeded());
        $this->assertFalse((new OutboundResponse(200, 'tooLarge'))->succeeded());
        $this->assertFalse((new OutboundResponse(null, 'noAnswer'))->succeeded());
    }
}
