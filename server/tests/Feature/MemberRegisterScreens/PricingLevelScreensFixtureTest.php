<?php

declare(strict_types=1);

namespace Tests\Feature\MemberRegisterScreens;

use Database\Fixtures\PricingLevelScreensFixture;
use Psr\Clock\ClockInterface;
use Tests\Feature\Sessions\SessionsTestCase;

/**
 * The fixture the browser spec of pricing levels builds with (docs/codingStandards.md, Tests): its member
 * reads, with their own personal token, a class of one level at the member's price, after now, of the
 * program made, and the Store without the item it does not show; its admin, who manages items, is given
 * that item by the list, and reads the program.
 */
final class PricingLevelScreensFixtureTest extends SessionsTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aPricingLevelScreensPassword';

    public function test_its_member_reads_the_class_with_their_token_and_the_store_leaves_the_item_out(): void
    {
        $fixture = $this->app->make(PricingLevelScreensFixture::class);

        $made = $fixture->classWithItem('Fixturelathe');
        $member = $fixture->member(self::PASSWORD);

        $asMember = ['Authorization' => 'Bearer '.$member['token']];
        $session = $this->callOperation('GET', '/api/v1/sessions/'.$made['event']->public_id, headers: $asMember)->assertOk();
        $this->assertSame('Fixturelathe program', $session->json('title'));
        $this->assertSame($made['program']->public_id, $session->json('program.id'));
        $this->assertSame(['member', 2000], [$session->json('priceFor'), $session->json('pricingLevels.0.memberPrice.amount')]);
        $this->assertCount(1, (array) $session->json('pricingLevels'));
        $this->assertGreaterThan($this->app->make(ClockInterface::class)->now(), new \DateTimeImmutable((string) $session->json('startsAt')));
        $this->assertTrue($session->json('yours.mayRegister'));
        $store = $this->callOperation('GET', '/api/v1/items?limit=200', headers: $asMember)->assertOk();
        $this->assertNotContains($made['item']->public_id, array_column((array) $store->json('items'), 'id'));
    }

    public function test_its_admin_is_given_the_item_the_store_does_not_show_and_reads_the_program(): void
    {
        $fixture = $this->app->make(PricingLevelScreensFixture::class);
        $made = $fixture->classWithItem('Fixturekiln');
        $admin = $fixture->admin(self::PASSWORD);
        $asAdmin = $this->callers->admin($admin['person'])['headers'];

        $items = $this->callOperation('GET', '/api/v1/items?limit=200', headers: $asAdmin)->assertOk();
        $program = $this->callOperation('GET', '/api/v1/programs/'.$made['program']->public_id, headers: $asAdmin)->assertOk();

        $listed = array_values(array_filter((array) $items->json('items'), static fn (mixed $item): bool => is_array($item) && $item['id'] === $made['item']->public_id));
        $this->assertSame(['Fixturekiln kit', false], [$listed[0]['name'] ?? null, $listed[0]['shownInStore'] ?? null]);
        $this->assertSame('Fixturekiln program', $program->json('name'));
        $this->assertCount(10, $admin['recoveryCodes']);
    }
}
