<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Services\Badges\BadgeEnrollments;

/**
 * When a phone was last used, worked out at each read from the uses its checks keep (docs/design.md API-26,
 * ACC-5), leaves the tag of its enrollment, so a use at a reader never moves it.
 */
final class BadgeEnrollmentTagTest extends BadgesTestCase
{
    public function test_a_use_of_a_phone_leaves_the_tag_of_its_enrollment(): void
    {
        $member = $this->callers->signedIn();
        $phone = $this->phoneOf($member['person']);
        $list = $this->enrollmentsOf($member['person']);
        $before = $this->callOperation('GET', $list, headers: $member['headers'])->assertStatus(200)->assertJsonPath('items.0.lastUsedAt', null);

        $this->app->make(BadgeEnrollments::class)->claimUse($phone['enrollment']->id, now()->subSecond()->toDateTimeImmutable(), now()->toDateTimeImmutable());

        $after = $this->callOperation('GET', $list, headers: $member['headers'])->assertStatus(200);
        $this->assertNotNull($after->json('items.0.lastUsedAt'));
        $this->assertSame($before->json('items.0.etag'), $after->json('items.0.etag'), 'Its last use is worked out at each read.');
    }
}
