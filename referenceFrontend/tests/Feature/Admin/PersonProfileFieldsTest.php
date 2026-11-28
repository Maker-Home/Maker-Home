<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use Tests\Support\InPlace;

/**
 * A person's values of the fields the organization defines for itself, on their page (docs/design.md
 * ADM-2, MEM-13): the Details section, the page's form, reads the fields in use and draws one for each class
 * the read gave, in the list's order, drawn disabled for a caller who may not change them, and its Save
 * sends only the values that changed, last, an emptied one as none, its refusal stopping it and marked on
 * its field.
 */
final class PersonProfileFieldsTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    public function test_a_caller_who_may_only_view_finds_each_class_given_drawn_disabled_and_a_class_not_given_left_out(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::values(true)));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::values(false)));
        $this->api->always('GET', '/api/v1/profileFields', 200, self::page(self::fields()));

        $all = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');
        $noAdmin = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');

        $this->assertMatchesRegularExpression('#>Cubby</label>.*name="profileFields\[locker\]\[value\]"\s+value="Cubby 12"[^>]*disabled.*>Pronouns</label>.*value="they/them"[^>]*disabled.*>Skills</label>.*value="Welding"[^>]*disabled#s', $all, 'Each value given is drawn in its field, disabled for a caller who may not change it.');
        $this->assertStringContainsString('>Skills</label>', $noAdmin);
        $this->assertStringNotContainsString('Cubby', $noAdmin, 'A class the read did not give is left out.');
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/profileFields'), 'The page reads the fields in use, once each time it opens.');
    }

    public function test_the_form_draws_a_field_for_each_class_given_with_its_value_from_the_list_of_fields(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::values(false)));
        $this->api->answer('GET', '/api/v1/profileFields', 200, self::page(self::fields()));

        $form = $this->get(self::PAGE)->assertOk();

        $form->assertSeeInOrder(['>Save</button>', 'data-testid="sectionDetails"', 'Leave a field empty to clear it.', 'for="details-profileFields-pronouns">Pronouns</label>', 'value="they/them"', 'for="details-profileFields-skills">Skills</label>', 'value="Welding"', 'for="details-profileFields-tshirt">T-shirt size</label>', 'value=""', 'Emergency contact'], false);
        $form->assertDontSee('Cubby')->assertSee('name="drawn[profileFields][skills][value]" value="Welding"', false);
        $this->assertSame([['limit' => '100']], array_column($this->api->callsTo('GET', '/api/v1/profileFields'), 'query'));
    }

    public function test_a_save_sends_only_the_changed_values_last_an_emptied_one_as_none(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->answer('PATCH', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('PUT', self::PERSON.'/profileFields', 200, self::person(self::OTHER, ['nameFields' => [], 'profileFields' => []]));

        $this->patch(self::PAGE, [
            'displayName' => 'Sample Renamed', 'drawn' => ['displayName' => 'Sample Person', 'profileFields' => ['pronouns' => self::text('they/them'), 'skills' => self::text('Welding'), 'tshirt' => self::text('')]],
            'profileFields' => ['pronouns' => self::text(''), 'skills' => self::text('Welding'), 'tshirt' => self::text('Large')], 'etag' => self::PERSON_TAG,
        ])->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'The details were saved.');

        $this->assertSame(['PATCH '.self::PERSON, 'PUT '.self::PERSON.'/profileFields'], array_values(array_filter(array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls), static fn (string $call): bool => ! str_starts_with($call, 'GET '))));
        $this->assertSame([['values' => [['fieldKey' => 'pronouns', 'value' => null], ['fieldKey' => 'tshirt', 'value' => 'Large']]]], array_column($this->api->callsTo('PUT', self::PERSON.'/profileFields'), 'body'));
    }

    public function test_a_refusal_stops_the_save_and_is_marked_on_its_field(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->answer('PATCH', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('PUT', self::PERSON.'/profileFields', 400, self::refusal('malformed', 'Some of what you entered is not right.', ['values.0.value' => 'Write at most 1000 characters.']));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::values(false)));
        $this->api->answer('GET', '/api/v1/profileFields', 200, self::page(self::fields()));
        $form = self::PAGE;

        $this->patch(self::PAGE, [
            'displayName' => 'Sample Renamed', 'drawn' => ['displayName' => 'Sample Person', 'profileFields' => ['skills' => self::text('Welding'), 'tshirt' => self::text('')]],
            'profileFields' => ['skills' => self::text('Welding'), 'tshirt' => self::text('Far too long')], 'etag' => self::PERSON_TAG,
        ])->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();

        $again->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false);
        $again->assertSee('<div class="invalid-feedback" id="details-profileFields-tshirt-error">Write at most 1000 characters.</div>', false)->assertSee('value="Far too long"', false);
    }

    /**
     * A text field's input as the form sends it.
     *
     * @param  string  $typed  What was typed.
     * @return array{type: string, value: string}
     */
    private static function text(string $typed): array
    {
        return ['type' => 'text', 'value' => $typed];
    }

    /**
     * The person's values of the fields, as the read gives them: the name and the profile classes, and
     * the admin class where it is given.
     *
     * @param  bool  $admin  Whether the read gives the admin class.
     * @return array<string, mixed>
     */
    private static function values(bool $admin): array
    {
        $values = [
            'nameFields' => [['fieldKey' => 'pronouns', 'name' => 'Pronouns', 'type' => 'text', 'value' => 'they/them']],
            'profileFields' => [['fieldKey' => 'skills', 'name' => 'Skills', 'type' => 'text', 'value' => 'Welding']],
        ];

        return $admin ? [...$values, 'adminFields' => [['fieldKey' => 'locker', 'name' => 'Cubby', 'type' => 'text', 'value' => 'Cubby 12']]] : $values;
    }

    /**
     * The fields in use, as listProfileFields answers them, one of each class and one with no value.
     *
     * @return list<array<string, mixed>>
     */
    private static function fields(): array
    {
        $field = static fn (string $key, string $name, string $visibility): array => ['key' => $key, 'etag' => '"r82c812250e799e697f421529fc8da0a1"', 'name' => $name, 'type' => 'text', 'choices' => null, 'visibility' => $visibility, 'inWebsiteDirectory' => false, 'createdAt' => self::at('-30 days'), 'updatedAt' => self::at('-30 days')];

        return [$field('locker', 'Cubby', 'admin'), $field('pronouns', 'Pronouns', 'name'), $field('skills', 'Skills', 'profile'), $field('tshirt', 'T-shirt size', 'profile')];
    }
}
