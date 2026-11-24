<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;

/**
 * A person's values of the organization's fields by each field's type (docs/design.md MEM-13), on the
 * admin's side: Edit details draws the one input of each of the six types from the value on record, a
 * choice the field no longer offers drawn chosen and said so, and its save sends in each type's form only
 * what changed, a cleared one as none; a refused value comes back as it was sent and marked; and the
 * Details card shows each value by its type.
 */
final class PersonProfileFieldTypesTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    public function test_edit_details_draws_the_input_of_each_type_with_a_choice_no_longer_offered_chosen(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::held()));
        $this->api->answer('GET', '/api/v1/profileFields', 200, self::page(self::fields()));

        $html = (string) $this->get(self::PAGE.'/details/edit')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<input type="text"\s+class="form-control" id="details-profileFields-note" name="profileFields\[note\]\[value\]" value="Hello"[^>]*maxlength="1000"#', $html);
        $this->assertMatchesRegularExpression('#<input type="number"\s+class="form-control" id="details-profileFields-height" name="profileFields\[height\]\[value\]" value="3.5"[^>]*step="any"#', $html);
        $this->assertMatchesRegularExpression('#<input type="date"\s+class="form-control" id="details-profileFields-joined" name="profileFields\[joined\]\[value\]" value="'.self::day().'"#', $html);
        $this->assertMatchesRegularExpression('#name="profileFields\[hasCar\]\[value\]"[^>]*>\s*<option value="">No answer</option>\s*<option value="true"\s*selected>Yes</option>\s*<option value="false"\s*>No</option>#', $html);
        $this->assertMatchesRegularExpression('#name="profileFields\[shirt\]\[value\]"[^>]*>\s*<option value="">No answer</option>\s*<option value="S"\s*>S</option>\s*<option value="M"\s*>M</option>\s*<option value="XL"\s*selected>XL \(no longer offered\)</option>#', $html);
        $this->assertStringContainsString('<legend class="form-label">Skills</legend>', $html);
        $this->assertMatchesRegularExpression('#name="profileFields\[skills\]\[value\]\[\]" value="Welding"\s*>#', $html, 'Welding is offered and not held.');
        $this->assertMatchesRegularExpression('#name="profileFields\[skills\]\[value\]\[\]" value="Wood"\s*checked#', $html);
        $this->assertMatchesRegularExpression('#name="profileFields\[skills\]\[value\]\[\]" value="Lathe"\s*checked[^>]*>\s*<span class="form-check-label">Lathe \(no longer offered\)</span>#', $html);
        $this->assertStringContainsString('<input type="hidden" name="profileFields[skills][type]" value="multipleChoice"', $html);
        $this->assertStringContainsString('<input type="hidden" name="drawn[profileFields][skills][value][1]" value="Lathe">', $html);
        $this->assertStringContainsString('<input type="hidden" name="drawn[profileFields][hasCar][value]" value="true">', $html);
    }

    public function test_a_save_sends_each_changed_value_in_its_types_form_and_a_cleared_one_as_none(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink);
        $this->api->answer('PUT', self::PERSON.'/profileFields', 200, self::person(self::OTHER));
        $this->api->answer('PUT', self::PERSON.'/profileFields', 200, self::person(self::OTHER));

        $this->post(self::PAGE.'/details', [
            'displayName' => 'Sample Person', 'drawn' => ['displayName' => 'Sample Person', 'profileFields' => self::drawn()],
            'profileFields' => [
                'note' => ['type' => 'text', 'value' => ''],
                'height' => ['type' => 'number', 'value' => '12'],
                'joined' => ['type' => 'date', 'value' => self::day()],
                'hasCar' => ['type' => 'boolean', 'value' => 'false'],
                'shirt' => ['type' => 'choice', 'value' => 'XL'],
                'skills' => ['type' => 'multipleChoice', 'value' => ['Lathe', 'Wood']],
            ],
            'etag' => self::PERSON_TAG,
        ])->assertRedirect('http://localhost'.self::PAGE);
        $this->post(self::PAGE.'/details', [
            'displayName' => 'Sample Person', 'drawn' => ['displayName' => 'Sample Person', 'profileFields' => self::drawn()],
            'profileFields' => ['height' => ['type' => 'number', 'value' => '3.50'], 'shirt' => ['type' => 'choice', 'value' => ''], 'skills' => ['type' => 'multipleChoice']],
            'etag' => self::PERSON_TAG,
        ])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame([
            ['values' => [['fieldKey' => 'note', 'value' => null], ['fieldKey' => 'height', 'value' => 12], ['fieldKey' => 'hasCar', 'value' => false]]],
            ['values' => [['fieldKey' => 'shirt', 'value' => null], ['fieldKey' => 'skills', 'value' => null]]],
        ], array_column($this->api->callsTo('PUT', self::PERSON.'/profileFields'), 'body'), 'A choice held and the same choices in another order are no change; nor is 3.50 beside 3.5.');
    }

    public function test_a_refused_value_comes_back_as_it_was_sent_marked_on_its_input(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonSendEmailConfirmationLink);
        $this->api->answer('PUT', self::PERSON.'/profileFields', 400, self::refusal('malformed', 'Some of what you entered is not right.', ['values.0.value' => 'Enter a number, such as 12 or 3.5.', 'values.1.value' => 'Choose only from the choices offered.']));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::held()));
        $this->api->answer('GET', '/api/v1/profileFields', 200, self::page(self::fields()));
        $form = self::PAGE.'/details/edit';

        $this->post(self::PAGE.'/details', [
            'displayName' => 'Sample Person', 'drawn' => ['displayName' => 'Sample Person', 'profileFields' => self::drawn()],
            'profileFields' => [...self::drawn(), 'height' => ['type' => 'number', 'value' => 'twelve'], 'skills' => ['type' => 'multipleChoice', 'value' => ['Welding']]],
            'etag' => self::PERSON_TAG,
        ])->assertRedirect('http://localhost'.$form);
        $html = (string) $this->get($form)->assertOk()->getContent();

        $this->assertSame([['fieldKey' => 'height', 'value' => 'twelve'], ['fieldKey' => 'skills', 'value' => ['Welding']]], array_column($this->api->callsTo('PUT', self::PERSON.'/profileFields'), 'body')[0]['values'] ?? null, 'A number not written as one is sent as typed, for the API to refuse.');
        $this->assertMatchesRegularExpression('#<input type="number"\s+class="form-control is-invalid" id="details-profileFields-height" name="profileFields\[height\]\[value\]" value="twelve"#', $html);
        $this->assertStringContainsString('<div class="invalid-feedback" id="details-profileFields-height-error">Enter a number, such as 12 or 3.5.</div>', $html);
        $this->assertMatchesRegularExpression('#value="Welding"\s*checked#', $html);
        $this->assertMatchesRegularExpression('#value="Wood"\s*>#', $html, 'The ticks are drawn as sent.');
        $this->assertMatchesRegularExpression('#value="Lathe"\s*>\s*<span class="form-check-label">Lathe \(no longer offered\)</span>#', $html, 'A choice no longer offered that the person holds is still drawn.');
        $this->assertStringContainsString('<div class="invalid-feedback d-block" id="details-profileFields-skills-error">Choose only from the choices offered.</div>', $html);
    }

    public function test_a_caller_who_may_not_change_the_details_sees_each_input_disabled_with_the_kits_sentence(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::held()));
        $this->api->answer('GET', '/api/v1/profileFields', 200, self::page(self::fields()));

        $html = (string) $this->get(self::PAGE.'/details/edit')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="profileFields\[height\]\[value\]" value="3.5"[^>]*disabled#', $html);
        $this->assertMatchesRegularExpression('#<select class="form-select" id="details-profileFields-shirt" name="profileFields\[shirt\]\[value\]" disabled#', $html);
        $this->assertMatchesRegularExpression('#value="Wood"\s*checked\s*disabled#', $html);
        $this->assertMatchesRegularExpression('#name="profileFields\[skills\]\[type\]" value="multipleChoice" disabled#', $html, 'Nothing of a field drawn disabled is sent.');
        $this->assertStringContainsString('<div class="form-hint" id="details-profileFields-skills-hint">'.NoPermission::WORDS.'</div>', $html);
    }

    public function test_the_details_card_shows_each_value_by_its_type(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::held()));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder([
            '<dt>Note</dt>', '<dd data-testid="ownField">Hello</dd>',
            '<dt>Height</dt>', '<dd data-testid="ownField">3.5</dd>',
            '<dt>Joined</dt>', '<dd data-testid="ownField">'.CarbonImmutable::now('UTC')->subYears(2)->format('F j, Y').'</dd>',
            '<dt>Has a car</dt>', '<dd data-testid="ownField">Yes</dd>',
            '<dt>Shirt size</dt>', '<dd data-testid="ownField">XL</dd>',
            '<dt>Skills</dt>', '<dd data-testid="ownField">Wood, Lathe</dd>',
        ], false);
    }

    /**
     * A day two years before now, as a date field holds it.
     */
    private static function day(): string
    {
        return CarbonImmutable::now('UTC')->subYears(2)->format('Y-m-d');
    }

    /**
     * The person's values, one of each type, as the read gives them: the shirt's size and one of the
     * skills are choices the fields no longer offer.
     *
     * @return array<string, mixed>
     */
    private static function held(): array
    {
        $value = static fn (string $key, string $name, string $type, mixed $value): array => ['fieldKey' => $key, 'name' => $name, 'type' => $type, 'value' => $value];

        return ['profileFields' => [
            $value('note', 'Note', 'text', 'Hello'),
            $value('height', 'Height', 'number', 3.5),
            $value('joined', 'Joined', 'date', self::day()),
            $value('hasCar', 'Has a car', 'boolean', true),
            $value('shirt', 'Shirt size', 'choice', 'XL'),
            $value('skills', 'Skills', 'multipleChoice', ['Wood', 'Lathe']),
        ]];
    }

    /**
     * The values Edit details carries as drawn, as its hidden fields send them.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function drawn(): array
    {
        return [
            'note' => ['type' => 'text', 'value' => 'Hello'],
            'height' => ['type' => 'number', 'value' => '3.5'],
            'joined' => ['type' => 'date', 'value' => self::day()],
            'hasCar' => ['type' => 'boolean', 'value' => 'true'],
            'shirt' => ['type' => 'choice', 'value' => 'XL'],
            'skills' => ['type' => 'multipleChoice', 'value' => ['Wood', 'Lathe']],
        ];
    }

    /**
     * The fields in use, one of each type, as listProfileFields answers them.
     *
     * @return list<array<string, mixed>>
     */
    private static function fields(): array
    {
        $field = static fn (string $key, string $name, string $type, ?array $choices = null): array => ['key' => $key, 'etag' => '"r82c812250e799e697f421529fc8da0a1"', 'name' => $name, 'type' => $type, 'choices' => $choices, 'visibility' => 'profile', 'inWebsiteDirectory' => false, 'createdAt' => self::at('-30 days'), 'updatedAt' => self::at('-30 days')];

        return [
            $field('note', 'Note', 'text'),
            $field('height', 'Height', 'number'),
            $field('joined', 'Joined', 'date'),
            $field('hasCar', 'Has a car', 'boolean'),
            $field('shirt', 'Shirt size', 'choice', ['S', 'M']),
            $field('skills', 'Skills', 'multipleChoice', ['Welding', 'Wood']),
        ];
    }
}
