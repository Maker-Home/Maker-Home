<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The search pages a line of pills adds from (App\Http\Controllers\Admin\Picks, docs/codingStandards.md,
 * Pages): each lists by name what its set holds, each result marked for the panel and a link back to the
 * form, and a person who may not list the set is told so in the kit's sentence and nothing is asked.
 */
final class PickSearchesTest extends AdminScreenTestCase
{
    public function test_the_certifications_are_searched_by_the_server_and_the_retired_ones_left_out(): void
    {
        $this->signInHolding([PermissionKey::CertificationsCertificationView->value]);
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser engraver'), self::certification('old', 'Old laser', A::MOMENT)]));

        $html = (string) $this->get('/admin/picks/certifications?search=laser')->assertOk()->getContent();

        $this->assertSame('laser', $this->api->callsTo('GET', '/api/v1/certifications')[0]['query']['search'] ?? null);
        $this->assertArrayNotHasKey('retired', $this->api->callsTo('GET', '/api/v1/certifications')[0]['query'], 'The picker asks the list as the API gives it by default, the retired ones left out.');
        $this->assertMatchesRegularExpression('#data-mh-combobox-option data-id="'.A::id('laser').'" data-name="Laser engraver"\s+data-testid="pickResult"#', $html);
        $this->assertStringNotContainsString('Old laser', $html);
        $this->assertStringContainsString('href="http://localhost/admin/picks/add?id='.A::id('laser').'&amp;name=Laser%20engraver"', $html);
    }

    public function test_a_person_who_may_not_list_the_certifications_is_told_so_and_nothing_is_asked(): void
    {
        $this->signInHolding([PermissionKey::EventsCourseView->value]);

        $this->get('/admin/picks/certifications?search=laser')->assertOk()->assertSee('<div class="form-hint" id="pickFind-hint">'.NoPermission::WORDS.'</div>', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/certifications'));
    }

    public function test_the_categories_are_matched_by_name(): void
    {
        $this->signInHolding([PermissionKey::EventsCourseView->value]);
        $this->api->answer('GET', '/api/v1/eventCategories', 200, A::list([['id' => A::id('wood'), 'etag' => '"r29e41192719c6c5380eaa09518bf1645"', 'name' => 'Woodworking', 'comingEventCount' => 0], ['id' => A::id('sewing'), 'etag' => '"rdffc9dc176fdf5ebf3ff9ecbefcc112b"', 'name' => 'Sewing', 'comingEventCount' => 0]]));

        $html = (string) $this->get('/admin/picks/categories?search=WOOD')->assertOk()->getContent();

        $this->assertStringContainsString('data-name="Woodworking"', $html);
        $this->assertStringNotContainsString('Sewing', $html);
    }

    public function test_the_agreements_are_the_documents_that_sign_matched_by_title(): void
    {
        $this->signInHolding([PermissionKey::EventsCourseView->value, PermissionKey::MessagesDocumentView->value]);
        $signing = ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false];
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::document('rules', 'Shop rules', $signing), self::document('consent', 'Laser consent', $signing), self::document('gone', 'Old rules', $signing, A::MOMENT)]));

        $html = (string) $this->get('/admin/picks/agreements?search=rules')->assertOk()->getContent();

        $this->assertSame('true', $this->api->callsTo('GET', '/api/v1/documents')[0]['query']['signing'] ?? null, 'Only the documents that sign are asked for.');
        $this->assertStringContainsString('data-name="Shop rules"', $html);
        $this->assertStringNotContainsString('Laser consent', $html);
        $this->assertStringNotContainsString('Old rules', $html);
    }

    public function test_the_areas_and_the_tools_are_one_list_each_saying_which_it_is(): void
    {
        $this->signInHolding([PermissionKey::AccessAreaView->value, PermissionKey::AccessToolView->value]);
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('shop', 'Wood shop'), PlaceScreensTest::area('office', 'Office')]));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('saw', 'Shop saw')]));

        $html = (string) $this->get('/admin/picks/places?search=shop')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-name="Shop saw"\s+data-type="Tool".*data-name="Wood shop"\s+data-type="Area"#s', $html, 'By name, each saying what it is.');
        $this->assertStringNotContainsString('Office', $html);
    }

    public function test_a_person_who_may_not_list_the_tools_is_told_so_and_nothing_is_asked(): void
    {
        $this->signInHolding([PermissionKey::AccessAreaView->value]);

        $this->get('/admin/picks/places?search=shop')->assertOk()->assertSee(NoPermission::WORDS);

        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/areas'), ...$this->api->callsTo('GET', '/api/v1/tools')]);
    }

    /**
     * A certification as listCertifications answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was retired; null for one in use.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, ?string $retiredAt = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rdb35383489b214fdd142d4b73de3f302"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A document as listDocuments answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  ?array<string, mixed>  $signing  How it is signed; null for one that is not.
     * @param  ?string  $retiredAt  When it was deleted; null for one in use.
     * @return array<string, mixed>
     */
    private static function document(string $word, string $title, ?array $signing, ?string $retiredAt = null): array
    {
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'audience' => null, 'audienceInUse' => true, 'inMenu' => true, 'signing' => $signing, 'version' => 1,
            'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => $retiredAt, 'linkAddress' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true]];
    }
}
