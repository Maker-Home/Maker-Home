<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;

/**
 * The Details section of the admin's page of a person, which is its form, as it draws a person's two names (docs/design.md MEM-13, D312): the legal
 * name, which only a caller who may correct a person changes, is drawn disabled with the kit's sentence
 * for anyone else and never left out; drawn for a caller who holds the permission, it is sent by
 * setPersonLegalName. The display name is drawn the same way against the permission to change a person.
 */
final class PersonNamesScreenTest extends AdminScreenTestCase
{
    /** The person whose details are edited. */
    private const string PERSON = 'PersonPersonPersonPe07';

    /** The person's page, which is their form. */
    private const string FORM = '/admin/people/'.self::PERSON;

    /**
     * Script the person's record, whose two names differ.
     */
    private function scriptPerson(): void
    {
        $this->api->answer('GET', '/api/v1/people/'.self::PERSON, 200, [
            'id' => self::PERSON,
            'etag' => '"r6703bfa646bef9ff4acf7c46d73d2cc6"', 'displayName' => 'Sam Sample', 'legalName' => 'Samira Sample-Legal', 'inChargeElsewhere' => false,
            'email' => 'sam@example.org', 'phone' => null, 'postalAddress' => null, 'emergencyContact' => null, 'contactPoints' => [],
        ]);
    }

    public function test_the_form_draws_every_name_field_for_the_view_permission_alone(): void
    {
        $this->assertControlsDisabledNotLeftOut(self::FORM, [PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView], function (): void {
            $this->answerOtherSections(self::PERSON);
            $this->scriptPerson();
        }, ['giveItem', 'recordPaper', 'changeSignIn', 'endAllSignIns', 'toAccount', 'grantCertification', 'assignAccessCard', 'scansLink', 'changesToPerson', 'changesByPerson', 'discard', 'discardItem']);
    }

    public function test_the_legal_name_is_drawn_disabled_with_the_sentence_without_the_permission_to_correct_a_person(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value, PermissionKey::MembersPersonPhotoView->value, PermissionKey::MembersPrivatePhotoView->value, PermissionKey::MembersPersonEdit->value, PermissionKey::MembersPersonEdit->value]);
        $this->scriptPerson();

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="details-legalName" name="legalName"\s+value="Samira Sample-Legal"[^>]*data-testid="legalName"[^>]*disabled#', $html);
        $this->assertMatchesRegularExpression('#<div class="form-hint" id="details-legalName-hint">'.preg_quote(NoPermission::WORDS, '#').'</div>#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="details-displayName"[^>]*disabled#', $html, 'The display name is changed with the permission to change a person.');
    }

    public function test_with_the_permission_to_correct_a_person_the_legal_name_is_drawn_and_sent_by_set_person_legal_name(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value, PermissionKey::MembersPersonPhotoView->value, PermissionKey::MembersPrivatePhotoView->value, PermissionKey::MembersDateOfBirthEdit->value, PermissionKey::MembersLegalNameEdit->value]);
        $this->scriptPerson();
        $this->api->answer('PUT', '/api/v1/people/'.self::PERSON.'/legalName', 200, ['id' => self::PERSON, 'etag' => '"r6703bfa646bef9ff4acf7c46d73d2cc6"', 'displayName' => 'Sam Sample', 'legalName' => 'Samira New-Legal']);

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();
        $this->patch('/admin/people/'.self::PERSON, ['legalName' => 'Samira New-Legal', 'drawn' => ['legalName' => 'Samira Sample-Legal'], 'etag' => '"r6703bfa646bef9ff4acf7c46d73d2cc6"'])
            ->assertRedirect('http://localhost/admin/people/'.self::PERSON);

        $this->assertMatchesRegularExpression('#id="details-legalName" name="legalName"\s+value="Samira Sample-Legal"\s+autocomplete="name"\s+maxlength="200"\s+data-testid="legalName"\s+required\s#', $html, 'The legal name is drawn to be typed in, one long line.');
        $this->assertDoesNotMatchRegularExpression('#id="details-legalName"[^>]*disabled#', $html);
        $this->assertSame([['legalName' => 'Samira New-Legal']], array_column($this->api->callsTo('PUT', '/api/v1/people/'.self::PERSON.'/legalName'), 'body'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/people/'.self::PERSON), 'Nothing else changed, so nothing else is sent.');
    }
}
