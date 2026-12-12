<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\AccessRecordWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The group Age rules on a tool's and an area's page (docs/design.md AGE-4, PRM-13), with the client faked,
 * beside what its save sends (PlaceEditScreensTest): under a band an area above holds, that area named with a
 * link to its page and its line in force; a sentence where every age is let in by themselves; and the group
 * drawn disabled with no Save and no More on a deleted tool. And the words the access record gives each
 * reason the client knows.
 */
final class PlaceAgeRulesScreensTest extends AdminScreenTestCase
{
    public function test_a_line_in_force_from_an_area_above_names_that_area_with_a_link_to_its_page(): void
    {
        $this->signInHolding(['access.tool.view', 'access.area.view']);
        $id = A::id('saw');
        $wood = ['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop'];
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone'], [$wood, null, null], ['alone', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Track saw'));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));

        $html = (string) $this->get('/admin/tools/'.$id)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="ageLineFromAbove">\s*<a href="http://localhost/admin/areas/'.A::id('wood').'">Wood shop</a>\s*sets “Shut out” for this age, which holds here whatever is chosen\.</div>#', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="ageLineFromAbove"'), 'Only the band the area sets names it.');
        $this->assertStringNotContainsString('Every age is let in by themselves.', $html);
    }

    public function test_where_every_line_in_force_is_alone_the_group_says_every_age_is_let_in(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('printer');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('printer', 'Printer'));

        $this->get('/admin/tools/'.$id)->assertOk()->assertSeeInOrder(['Age rules', 'Every age is let in by themselves.', 'Under 16', 'Alone: let in by themselves']);
    }

    public function test_a_deleted_tool_draws_the_group_disabled_with_no_save_and_no_more(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $id = A::id('saw');
        $this->api->respond('GET', '/api/v1/tools/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Track saw'));

        $page = $this->get('/admin/tools/'.$id)->assertOk();

        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<fieldset class="mb-0" disabled data-testid="placeAgeLinesGroup">#', $html);
        $head = InPlace::part($html, 'placeHead');
        $this->assertStringNotContainsString('data-testid="save"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertStringContainsString('Deleted', $head);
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
