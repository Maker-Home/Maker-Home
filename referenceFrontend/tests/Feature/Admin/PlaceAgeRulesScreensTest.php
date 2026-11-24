<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\AccessRecordWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Age rules card on a tool's and an area's page (docs/design.md AGE-4, PRM-13), with the client
 * faked: a row for each band with its line in force in words, the area above that sets one named with a
 * link to its page, and a sentence where every age is let in by themselves, with no press of its own (the
 * age rules are a group of the place's one Edit, PlaceEditScreensTest); the page's Edit drawn disabled for
 * a person who may not manage the place, and left out on a deleted one. And the words the access record
 * gives each reason the client knows.
 */
final class PlaceAgeRulesScreensTest extends AdminScreenTestCase
{
    public function test_a_tools_card_says_each_bands_line_in_force_with_no_press_of_its_own(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $page = $this->get('/admin/tools/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Requires', 'Age rules', 'Under 16', 'Shut out', '16 to 17', 'Let in only while their guardian is present', '18 and over', 'Let in by themselves', 'Hardware']);
        $this->assertStringNotContainsString('Edit age rules', InPlace::part((string) $page->getContent(), 'placeAgeRules'), 'The age rules are a group of the tool\'s Edit.');
        $page->assertDontSee('Every age is let in by themselves.')->assertDontSee('data-testid="ageRuleFrom"', false);
    }

    public function test_an_areas_card_says_its_own_lines(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + self::lines(['withGuardian', 'withGuardian', 'alone']) + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Age rules', 'Under 16', 'Let in only while their guardian is present', '16 to 17', 'Let in only while their guardian is present', '18 and over', 'Let in by themselves', 'Areas inside']);
    }

    public function test_a_line_in_force_from_an_area_above_names_that_area_with_a_link_to_its_page(): void
    {
        $this->signInHolding(['access.tool.view', 'access.area.view']);
        $id = A::id('saw');
        $wood = ['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop'];
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone'], [$wood, null, null], ['alone', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $card = InPlace::part((string) $this->get('/admin/tools/'.$id)->assertOk()->getContent(), 'placeAgeRules');

        $this->assertMatchesRegularExpression('#Shut out\s*<div class="form-hint" data-testid="ageRuleFrom">Set by\s*<a href="http://localhost/admin/areas/'.A::id('wood').'">Wood shop</a>,\s*which holds here\.</div>#', $card);
        $this->assertSame(1, substr_count($card, 'data-testid="ageRuleFrom"'), 'Only the band the area sets names it.');
    }

    public function test_where_every_line_in_force_is_alone_the_card_says_every_age_is_let_in(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('printer');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('printer', 'Printer'));

        $this->get('/admin/tools/'.$id)->assertOk()->assertSeeInOrder(['Age rules', 'Every age is let in by themselves.', 'Under 16', 'Let in by themselves']);
    }

    public function test_a_person_who_may_not_manage_the_tool_sees_the_card_and_edit_drawn_disabled(): void
    {
        $this->signInHolding(['access.tool.view']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $page = $this->get('/admin/tools/'.$id);

        $page->assertSeeInOrder(['Age rules', 'Under 16', 'Shut out']);
        PlaceScreensTest::assertDrawnDisabled($page, 'editPlace');
    }

    public function test_a_deleted_tool_shows_its_card(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $page = $this->get('/admin/tools/'.$id);

        $page->assertSeeInOrder(['Age rules', 'Under 16', 'Shut out'])->assertDontSee('data-testid="editPlace"', false);
    }

    public function test_the_access_record_gives_every_reason_its_words(): void
    {
        $words = [
            'agreementMissing' => 'Not signed yet', 'ageLimit' => 'Age limit', 'guardianRequired' => 'Guardian needed',
            'certificationMissing' => 'Certification missing', 'certificationExpired' => 'Certification expired',
            'passNotValidNow' => 'Pass not valid now', 'passNotValidHere' => 'Pass not valid here', 'registrationCanceled' => 'Registration canceled',
            'addressNotConfirmed' => 'Email not confirmed', 'instructorNotPresent' => 'Instructor not present',
        ];
        foreach ($words as $reason => $said) {
            $this->assertSame($said, AccessRecordWords::reason($reason));
        }
    }

    /**
     * A place's age lines as the API answers them, for the three bands under 16, 16 to 17 and 18 and over.
     *
     * @param  list<string>  $inForce  Each band's line in force.
     * @param  list<?array<string, string>>  $from  The area above that sets each band's line in force; null for none.
     * @param  ?list<string>  $own  Each band's own line; the line in force where null.
     * @return array<string, mixed>
     */
    private static function lines(array $inForce, array $from = [null, null, null], ?array $own = null): array
    {
        $bands = [[0, 16], [16, 18], [18, null]];
        $lines = [];
        foreach ($bands as $at => [$fromAge, $untilAge]) {
            $lines[] = ['fromAge' => $fromAge, 'untilAge' => $untilAge, 'line' => ($own ?? $inForce)[$at], 'lineInForce' => $inForce[$at], 'lineInForceFrom' => $from[$at]];
        }

        return ['ageLines' => $lines];
    }
}
