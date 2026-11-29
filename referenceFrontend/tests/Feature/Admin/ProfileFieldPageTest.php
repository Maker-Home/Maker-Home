<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\ProfileFields\ShowProfileField;
use App\Services\Admin\AdminFeedback;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A profile field's page, which is its form (docs/design.md MEM-13, ADM-1, D317): the list of fields leads to
 * each with its address and the page steps through it, by key (readProfileFieldNeighbors); the page draws the
 * fields the old Edit drew, its key and its type as text, with the words before an answer would be lost; Save
 * sends what the old form sent for the same choices, with the field's tag, and nothing for a form sent as drawn;
 * a refusal keeps what was typed; Delete sends its tag, says how many values went and goes on only to a way back
 * that is a page of the admin screens; and without the permissions the fields, Save and Delete are drawn
 * disabled with the kit's words.
 */
final class ProfileFieldPageTest extends AdminScreenTestCase
{
    /** The fields' path at the API. */
    private const string FIELDS = '/api/v1/profileFields';

    /** A version tag as the list draws one. */
    private const string ETAG = '"r0a0b0c0d0e0f00112233445566778899"';

    /** The list's address, as a row's link carries it. */
    private const string FROM = 'from=%2Fadmin%2FprofileFields';

    /**
     * A field as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  string  $name  Its name.
     * @param  string  $visibility  Who sees a person's value.
     * @param  bool  $inWebsiteDirectory  Whether a member may show it in the website directory.
     * @param  string  $type  Its type.
     * @param  ?list<string>  $choices  Its choices, for a choice type.
     * @param  ?int  $valueCount  How many people have a value, as a person who manages the fields is told.
     * @return array<string, mixed>
     */
    private static function field(string $key, string $name, string $visibility = 'profile', bool $inWebsiteDirectory = false, string $type = 'text', ?array $choices = null, ?int $valueCount = 0): array
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');

        return ['key' => $key, 'etag' => self::ETAG, 'name' => $name, 'type' => $type, 'choices' => $choices, 'visibility' => $visibility, 'inWebsiteDirectory' => $inWebsiteDirectory, 'valueCount' => $valueCount, 'createdAt' => $now, 'updatedAt' => $now];
    }

    /**
     * A person who manages the fields.
     */
    private function signInManagingFields(): void
    {
        $this->signInHolding([PermissionKey::MembersProfileFieldCreate->value, PermissionKey::MembersProfileFieldDelete->value, PermissionKey::MembersProfileFieldEdit->value]);
    }

    public function test_the_list_leads_to_each_field_with_its_address_and_the_page_steps_through_it_by_key(): void
    {
        $this->signInManagingFields();
        $listed = A::list([self::field('height', 'Height'), self::field('skills', 'Skills', 'name', true), self::field('tShirtSize', 'T-shirt size')]);
        $this->api->answer('GET', self::FIELDS, 200, $listed);
        $this->api->answer('GET', self::FIELDS, 200, $listed);
        $this->api->answer('GET', self::FIELDS.'/skills/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => ['id' => 'height', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'Height'],
            'next' => ['id' => 'tShirtSize', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'T-shirt size'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $list = (string) $this->get('/admin/profileFields')->assertOk()->getContent();
        $page = $this->get('/admin/profileFields/skills?'.self::FROM)->assertOk();

        $this->assertStringContainsString('<a href="http://localhost/admin/profileFields/skills?'.self::FROM.'">Skills</a>', $list, 'A row\'s name leads to the field\'s page with the list\'s address.');
        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, ShowProfileField::HEAD);
        $this->assertStringContainsString('href="http://localhost/admin/profileFields/height?'.self::FROM.'" rel="prev"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/profileFields/tShirtSize?'.self::FROM.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('data-mh-record-form="'.ShowProfileField::FORM_ID.'"', $head);
        $this->assertStringContainsString('action="http://localhost/admin/profileFields/skills?'.self::FROM.'"', $head, 'Delete keeps where the page was opened from.');
        $this->assertStringContainsString('href="http://localhost/admin/profileFields/skills?'.self::FROM.'" data-mh-target="'.ShowProfileField::DETAILS.'"', $head, 'Discard keeps the list.');
        $form = InPlace::part($html, ShowProfileField::FORM_PART);
        $this->assertStringContainsString('action="http://localhost/admin/profileFields/skills?'.self::FROM.'" data-mh-target="'.ShowProfileField::DETAILS.'"', $form, 'Save keeps where the page was opened from.');
        $page->assertDontSee('/edit"', false)->assertDontSee('data-testid="editProfileField"', false)->assertDontSee('href="#profileFieldSection"', false);
        $this->assertStringNotContainsString('mh-record-section__title', $html, 'One section, drawn as its card, with no second heading over it.');
        $this->assertCount(1, $this->api->callsTo('GET', self::FIELDS.'/skills/neighbors'));
    }

    public function test_a_neighbor_whose_id_the_page_would_not_take_is_not_offered(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));
        $this->api->answer('GET', self::FIELDS.'/skills/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => ['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'Not a key'],
            'next' => ['id' => 'tShirtSize', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'T-shirt size'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $head = InPlace::part((string) $this->get('/admin/profileFields/skills?'.self::FROM)->assertOk()->getContent(), ShowProfileField::HEAD);

        $this->assertStringNotContainsString('Kq7mZx2NvR9tLb4WpY8sHd', $head);
        $this->assertStringNotContainsString('rel="prev"', $head, 'No Previous for an id that is not a key.');
        $this->assertStringContainsString('href="http://localhost/admin/profileFields/tShirtSize?'.self::FROM.'" rel="next"', $head);
    }

    public function test_the_page_draws_the_old_forms_fields_and_words_with_the_key_and_the_type_as_text(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('first', 'First field')], 'later'));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('size', 'Size', 'profile', false, 'choice', ['S', 'M'], 2)]));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('size', 'Size', 'admin', false, 'choice', ['S', 'M'], 1)]));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('size', 'Size', 'admin', false, 'choice', ['S', 'M'], 0)]));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('height', 'Height', 'name', true, 'number')]));

        $two = (string) $this->get('/admin/profileFields/size')->assertOk()->getContent();
        $one = (string) $this->get('/admin/profileFields/size')->assertOk()->getContent();
        $none = (string) $this->get('/admin/profileFields/size')->assertOk()->getContent();
        $number = (string) $this->get('/admin/profileFields/height')->assertOk()->getContent();

        $this->assertSame(['cursor' => 'later', 'limit' => '100'], $this->api->callsTo('GET', self::FIELDS)[1]['query'], 'The field is found on a later page of the list.');
        $this->assertStringContainsString('<code data-testid="profileFieldKey">size</code><div class="form-hint">Can&#039;t be changed.</div>', $two);
        $this->assertStringContainsString('<span data-testid="profileFieldType">Single choice</span><div class="form-hint">Can&#039;t be changed.</div>', $two);
        $this->assertDoesNotMatchRegularExpression('#name="(key|type)"#', $two, 'The key and the type are never sent.');
        $this->assertMatchesRegularExpression('#name="name"\s+value="Size"#', $two);
        $this->assertMatchesRegularExpression('#name="choices"[^>]*>S\nM</textarea>#', $two);
        $this->assertStringContainsString('People who picked a choice you remove keep it until they change their answer.', $two);
        $this->assertMatchesRegularExpression('#value="name"\s*disabled required[^>]*>#', $two);
        $this->assertMatchesRegularExpression('#value="profile" required checked[^>]*>#', $two);
        $this->assertMatchesRegularExpression('#value="admin" required[^>]*>#', $two, 'A narrower class stays open.');
        $this->assertStringContainsString('2 people have a value. To show this field to more people, delete it and make a new one.', $two);
        $this->assertStringContainsString('data-mh-enabled-when="visibility:name profile"', $two);
        $this->assertStringContainsString('A field only admins see is never shown in the website directory.', $two);
        $this->assertStringContainsString('<dd class="col-7" data-testid="profileFieldValues">2</dd>', $two);
        $this->assertStringContainsString('<p>2 people have a value for this field, and deleting it removes them all.</p>', $two);
        $this->assertStringContainsString("<code>size</code> can't be used again. Courses that let instructors edit this field no longer list it.", $two);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::ETAG).'">', $two);
        $this->assertMatchesRegularExpression('#value="name"\s*disabled required[^>]*>.*value="profile"\s*disabled required[^>]*>#s', $one);
        $this->assertStringContainsString('1 person has a value. To show this field to more people, delete it and make a new one.', $one);
        $this->assertDoesNotMatchRegularExpression('#name="visibility"[^>]*disabled#', $none);
        $this->assertStringNotContainsString('To show this field to more people', $none);
        $this->assertStringContainsString('<span data-testid="profileFieldType">Number</span>', $number);
        $this->assertStringNotContainsString('name="choices"', $number);
        $this->assertStringNotContainsString('name="drawnChoices"', $number);
        $this->assertMatchesRegularExpression('#name="inWebsiteDirectory" value="1"\s+checked#', $number);
    }

    public function test_save_sends_the_old_forms_body_with_the_fields_tag_and_a_form_sent_as_drawn_sends_nothing(): void
    {
        $this->signInManagingFields();
        $this->api->fallback('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills', 'name', true), self::field('size', 'Size', 'profile', false, 'multipleChoice', ['S', 'M'], 2)]));
        $this->api->fallback('GET', self::FIELDS.'/skills/neighbors', 200, ['etag' => '"r5e3a163a961535d1bce369dbf44b351d"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 2, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->answer('PATCH', self::FIELDS.'/skills', 200, self::field('skills', 'Skills and trades', 'profile'));
        $this->api->answer('PATCH', self::FIELDS.'/size', 200, self::field('size', 'Size', 'profile', false, 'multipleChoice', ['M', 'L']));
        $skills = self::sentAsDrawn((string) $this->get('/admin/profileFields/skills?'.self::FROM)->assertOk()->getContent());
        $size = self::sentAsDrawn((string) $this->get('/admin/profileFields/size')->assertOk()->getContent());

        $this->patch('/admin/profileFields/skills', $skills)->assertRedirect(url('/admin/profileFields/skills?'.self::FROM))->assertSessionHas(AdminFeedback::DONE, 'Nothing was changed.');
        $this->patch('/admin/profileFields/size', ['choices' => "S\r\nM\r\n"] + $size)->assertRedirect(url('/admin/profileFields/size'))->assertSessionHas(AdminFeedback::DONE, 'Nothing was changed.');
        $this->assertSame([], $this->api->callsTo('PATCH', self::FIELDS.'/skills'), 'A form sent as drawn calls nothing.');
        $this->assertSame([], $this->api->callsTo('PATCH', self::FIELDS.'/size'));

        $this->patch('/admin/profileFields/skills', ['name' => 'Skills and trades', 'visibility' => 'profile', 'key' => 'other', 'type' => 'number'] + $skills)
            ->assertRedirect(url('/admin/profileFields/skills?'.self::FROM))->assertSessionHas(AdminFeedback::DONE, 'Saved Skills and trades.');
        $this->patch('/admin/profileFields/size', ['choices' => " M \r\n\r\nL"] + $size)->assertRedirect(url('/admin/profileFields/size'));

        $call = $this->api->callsTo('PATCH', self::FIELDS.'/skills');
        $this->assertCount(1, $call);
        $this->assertSame(['name' => 'Skills and trades', 'visibility' => 'profile', 'inWebsiteDirectory' => true], $call[0]['body'], 'The old form\'s body, and never the key or the type.');
        $this->assertSame(self::ETAG, $call[0]['headers']['If-Match']);
        $this->assertSame(['name' => 'Size', 'visibility' => 'profile', 'inWebsiteDirectory' => false, 'choices' => ['M', 'L']], $this->api->callsTo('PATCH', self::FIELDS.'/size')[0]['body'], 'A change of the choices alone sends the whole body, the choices whole.');
    }

    public function test_a_refusal_comes_back_to_the_page_with_what_was_typed(): void
    {
        $this->signInManagingFields();
        $words = 'People have written values of this field for fewer readers. Delete it and make a new field to open it wider.';
        $this->api->answer('PATCH', self::FIELDS.'/skills', 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['visibility' => $words]));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills', 'admin')]));

        $this->from('/admin/profileFields/skills')->patch('/admin/profileFields/skills', ['etag' => self::ETAG, 'name' => 'Skills typed', 'visibility' => 'name', 'drawnName' => 'Skills', 'drawnVisibility' => 'admin', 'drawnInWebsiteDirectory' => '0'])
            ->assertRedirect(url('/admin/profileFields/skills'));
        $again = (string) $this->get('/admin/profileFields/skills')->assertOk()->getContent();

        $this->assertStringContainsString('<div class="invalid-feedback d-block" id="profileFieldChange-visibility-error">'.$words.'</div>', InPlace::part($again, ShowProfileField::FORM_PART));
        $this->assertMatchesRegularExpression('#value="name" required checked#', $again);
        $this->assertMatchesRegularExpression('#name="name"\s+value="Skills typed"#', $again);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($again, ShowProfileField::HEAD), 'The head starts with its changes not saved.');
    }

    public function test_a_stale_tag_through_save_is_refused_with_what_was_typed(): void
    {
        $this->signInManagingFields();
        $this->api->answer('PATCH', self::FIELDS.'/skills', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));

        $this->from('/admin/profileFields/skills')->patch('/admin/profileFields/skills', ['etag' => self::ETAG, 'name' => 'Skills typed', 'visibility' => 'profile', 'drawnName' => 'Skills', 'drawnVisibility' => 'profile', 'drawnInWebsiteDirectory' => '0'])
            ->assertRedirect(url('/admin/profileFields/skills'));
        $again = (string) $this->get('/admin/profileFields/skills')->assertOk()->getContent();

        $this->assertSame(self::ETAG, $this->api->callsTo('PATCH', self::FIELDS.'/skills')[0]['headers']['If-Match']);
        $this->assertStringContainsString(self::CHANGED_SINCE, $again);
        $this->assertMatchesRegularExpression('#name="name"\s+value="Skills typed"#', $again);
    }

    public function test_delete_sends_its_tag_says_how_many_values_went_and_goes_on_only_to_a_page_of_the_admin_screens(): void
    {
        $this->signInManagingFields();
        $this->api->fallback('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));
        $this->api->fallback('GET', self::FIELDS.'/skills/neighbors', 200, ['etag' => '"r5e3a163a961535d1bce369dbf44b351d"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->answer('DELETE', self::FIELDS.'/skills', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $this->api->answer('DELETE', self::FIELDS.'/skills', 200, ['key' => 'skills', 'etag' => self::ETAG, 'valuesRemoved' => 3]);
        $this->api->answer('DELETE', self::FIELDS.'/skills', 200, ['key' => 'skills', 'etag' => self::ETAG, 'valuesRemoved' => 1]);
        $page = '/admin/profileFields/skills?from=%2Fadmin%2FprofileFields%3Fcursor%3Dtwo';

        $head = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowProfileField::HEAD);
        $this->assertStringContainsString('<input type="hidden" name="name" value="Skills">', $head);
        $this->delete($page, ['etag' => self::ETAG, 'name' => 'Skills'])->assertRedirect(url($page));
        $this->get($page)->assertOk()->assertSee(self::CHANGED_SINCE);
        $this->delete($page, ['etag' => self::ETAG, 'name' => 'Skills'])->assertRedirect(url('/admin/profileFields?cursor=two'))->assertSessionHas(AdminFeedback::DONE, 'Deleted Skills. 3 values removed.');
        $this->delete('/admin/profileFields/skills?from='.urlencode('https://elsewhere.example/admin/profileFields'), ['etag' => self::ETAG, 'name' => 'Skills'])
            ->assertRedirect(url('/admin/profileFields'))->assertSessionHas(AdminFeedback::DONE, 'Deleted Skills. 1 value removed.');

        $sent = $this->api->callsTo('DELETE', self::FIELDS.'/skills');
        $this->assertCount(3, $sent, 'Each press sends one call.');
        $this->assertSame(self::ETAG, $sent[1]['headers']['If-Match']);
    }

    public function test_without_the_permissions_the_fields_save_and_delete_are_disabled_with_the_kits_words(): void
    {
        $view = [PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView];
        $this->signInHolding(array_map(static fn (PermissionKey $permission): string => $permission->value, $view));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));

        $page = $this->get('/admin/profileFields/skills')->assertOk();

        $html = (string) $page->getContent();
        self::assertControlDisabled($page, 'retireProfileField');
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="You do not have permission for this\." data-testid="save">Save/', $html);
        $this->assertMatchesRegularExpression('#<fieldset\s+disabled data-testid="profileFieldFields">#', $html);
        $this->assertStringContainsString('data-testid="profileFieldNoPermission">You do not have permission for this.</div>', $html);
        $this->assertControlsDisabledNotLeftOut('/admin/profileFields/skills', $view, function (): void {
            $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));
        }, ['discard', 'discardItem']);
    }

    public function test_a_key_on_no_page_of_the_list_is_not_found(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));

        $this->get('/admin/profileFields/gone?'.self::FROM)->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', self::FIELDS.'/gone/neighbors'));
    }

    /**
     * What a browser sends of the page's form as it is drawn: every control that is not disabled, a box only
     * where it is ticked, a text area's line breaks as two characters, by name, as the server reads it.
     *
     * @param  string  $html  The page.
     * @return array<array-key, mixed>
     */
    private static function sentAsDrawn(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowProfileField::FORM_ID);
        self::assertNotNull($form, 'The page draws its form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $control) {
            $type = strtolower((string) $control->getAttribute('type'));
            if ($control->hasAttribute('disabled') || $control->closest('fieldset[disabled]') !== null || in_array($type, ['file', 'submit', 'button'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && ! $control->hasAttribute('checked'))) {
                continue;
            }
            $value = match (strtolower($control->tagName)) {
                'textarea' => str_replace("\n", "\r\n", (string) $control->textContent),
                'select' => ($control->querySelector('option[selected]') ?? $control->querySelector('option'))?->getAttribute('value') ?? '',
                default => $control->getAttribute('value') ?? '',
            };
            $pairs[] = rawurlencode((string) $control->getAttribute('name')).'='.rawurlencode((string) $value);
        }
        parse_str(implode('&', $pairs), $sent);

        return $sent;
    }
}
