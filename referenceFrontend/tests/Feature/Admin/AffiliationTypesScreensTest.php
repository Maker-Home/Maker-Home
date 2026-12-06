<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin screens for the affiliation types for a lower price (docs/design.md MEM-23): the list, by name, a
 * retired type greyed "Retired" with nothing to press; New and Rename, each a form's own page the list
 * opens in a modal, and Retire behind the "are you sure" box; each drawn disabled for a person who may not
 * make its call; and the name a new type is sent with.
 */
final class AffiliationTypesScreensTest extends AdminScreenTestCase
{
    /** The types' path at the API. */
    private const string TYPES = '/api/v1/affiliationTypes';

    /**
     * A type as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  bool  $retired  Whether it is retired.
     * @return array<string, mixed>
     */
    private static function type(string $word, string $name, bool $retired = false): array
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');

        return ['id' => A::id($word), 'etag' => '"r45e31f1dc70ebe9c95bcf4bb3ddb7bfe"', 'name' => $name, 'retiredAt' => $retired ? $now : null, 'createdAt' => $now, 'updatedAt' => $now];
    }

    public function test_the_types_are_listed_with_new_rename_and_retire_and_a_retired_one_greyed(): void
    {
        $this->signInHolding(['members.affiliationType.view', 'members.affiliationType.create', 'members.affiliationType.edit', 'members.affiliationType.delete']);
        $this->api->answer('GET', self::TYPES, 200, A::list([self::type('student', 'Student'), self::type('old', 'Old card', true)]));

        $page = $this->get('/admin/affiliationTypes');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Affiliations');
        $page->assertSeeInOrder(['Student', 'Old card']);
        $page->assertSee('href="http://localhost/admin/affiliationTypes/new" data-mh-modal data-mh-target="affiliationTypesList" data-testid="newAffiliationType">New affiliation type</a>', false);
        $page->assertSee('href="http://localhost/admin/affiliationTypes/'.A::id('student').'/rename"', false);
        $page->assertSee('Delete Student?')->assertDontSee('Delete Old card?');
        $page->assertSee('data-testid="retired"', false)->assertSee('Retired');
    }

    public function test_a_person_who_may_not_name_types_sees_new_rename_and_retire_disabled(): void
    {
        $this->signInHolding(['members.affiliationType.view']);
        $this->api->answer('GET', self::TYPES, 200, A::list([self::type('student', 'Student')]));

        $page = $this->get('/admin/affiliationTypes');

        foreach (['newAffiliationType', 'renameAffiliationType', 'retireAffiliationType'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
    }

    public function test_the_new_types_form_at_its_own_address_draws_its_save_disabled_for_one_who_may_not_add_types(): void
    {
        $this->signInHolding(['members.affiliationType.view']);

        $form = $this->get('/admin/affiliationTypes/new')->assertOk();

        self::assertControlDisabled($form, 'modalSave');
        $form->assertDontSee('>Add the affiliation type</button>', false);
    }

    public function test_a_new_type_is_sent_with_its_name_and_key(): void
    {
        $this->signInHolding(['members.affiliationType.view', 'members.affiliationType.create']);
        $this->api->answer('POST', self::TYPES, 201, self::type('student', 'Student'));

        $this->post('/admin/affiliationTypes', ['name' => 'Student', 'idempotencyKey' => str_repeat('b', 32)])
            ->assertRedirect('http://localhost/admin/affiliationTypes')->assertSessionHas('admin.done', 'The affiliation type was added.');

        $sent = $this->api->callsTo('POST', self::TYPES);
        $this->assertSame([['name' => 'Student']], array_column($sent, 'body'));
    }
}
