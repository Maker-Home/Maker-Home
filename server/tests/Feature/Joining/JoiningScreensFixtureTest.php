<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Models\Documents\Document;
use App\Models\Memberships\Plan;
use Database\Fixtures\JoiningScreensFixture;
use Database\Fixtures\MembershipFixture;
use Tests\ApiTestCase;

/**
 * The fixture the browser specs of joining online build with (docs/codingStandards.md, Tests): its plan
 * is one the public can buy, and a visitor who joins it is asked the one agreement it made, which holds
 * memberships today; its person signs in with no membership; and the standing it reads is that of whoever
 * signs in with the address, or none.
 */
final class JoiningScreensFixtureTest extends JoiningTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aJoiningScreensPassword';

    public function test_its_plan_is_for_sale_and_a_visitor_is_asked_the_one_agreement_it_made(): void
    {
        $fixture = $this->app->make(JoiningScreensFixture::class);

        $made = $fixture->plan();

        $plan = $this->stored(Plan::class)->where('name', $made['planName'])->sole();
        $this->assertTrue($plan->public_can_buy);
        $holding = $this->stored(Document::class)->whereNotNull('signing_holds_memberships_from')->sole();
        $started = $this->join($plan, $this->visitor())->assertStatus(201);
        $this->assertSame([$holding->public_id], array_map(static fn (array $asked): string => (string) $asked['documentId'], (array) $started->json('purchase.agreements')), 'A visitor is asked it today.');
    }

    public function test_its_person_signs_in_with_no_membership_and_the_standing_is_read_by_the_address(): void
    {
        $fixture = $this->app->make(JoiningScreensFixture::class);

        $person = $fixture->personWithSignIn(self::PASSWORD);

        $this->assertSame(['standing' => null], ApiTestCase::withoutTags($fixture->standingOf($person['address'])));
        $this->assertSame(['standing' => null], ApiTestCase::withoutTags($fixture->standingOf('nobody-'.bin2hex(random_bytes(4)).'@example.org')));
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $person['person']);
        $this->assertSame(['standing' => 'good'], ApiTestCase::withoutTags($fixture->standingOf($person['address'])));
    }
}
