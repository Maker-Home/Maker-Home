<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Tests\Support\InPlace;

/**
 * A person's ID checks on their admin page (docs/design.md MEM-13, MEM-18): the ID check card, read with
 * the person, says whether and how they were checked and whether the check accepted their legal name; Check
 * ID records a check in a modal, with the legal name as the ID shows it where it changed and the document
 * is a government ID; a locked legal name is drawn disabled there and in the Details section of the person's page, which then asks a
 * reason; and the page's head marks a locked legal name. Every control is drawn disabled for a caller who
 * lacks its permission, and on the caller's own record.
 */
final class PersonIdentityCheckTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string FORM = self::PAGE.'/identityChecks/new';

    private const string CHECKER = 'CheckerCheckerChecke01';

    private const string LOCKED_HINT = 'An earlier ID check accepted this name. An admin who may correct names changes it.';

    public function test_an_id_check_saved_from_the_modal_redraws_the_card_and_the_head_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckCreate);
        $this->api->answer('POST', self::PERSON.'/identityChecks', 201, self::check('drivingLicense', '-1 minute'));
        $this->api->answer('GET', self::PERSON, 200, self::withChecks([self::check('drivingLicense', '-1 minute')], ['legalName' => 'Samira Sample', 'legalNameLocked' => true]));

        $this->call('POST', self::PAGE.'/identityChecks', ['documentType' => 'drivingLicense', 'legalName' => 'Samira Sample', 'drawn' => ['legalName' => 'Samira Sample'], 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::IDENTITY))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::IDENTITY);

        $this->assertStringContainsString('data-testid="newestCheck">Driving license', $parts['identityChecks']);
        $this->assertStringContainsString('data-testid="legalNameChecked">ID checked</span>', $parts['personHead']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">ID check recorded.</div>', $html);
    }

    /**
     * The person's read, with their ID checks included.
     *
     * @param  list<array<string, mixed>>  $checks  The checks, newest first.
     * @param  array<string, mixed>  $fields  Fields of the person in place of the defaults.
     * @param  string  $id  The person's id.
     * @return array<string, mixed>
     */
    private static function withChecks(array $checks, array $fields = [], string $id = self::OTHER): array
    {
        return self::person($id, [
            'legalNameLocked' => false,
            'included' => ['identityChecks' => ['items' => $checks, 'previousCursor' => null, 'nextCursor' => null]],
            'includable' => ['identityChecks'],
            'includeWaiting' => [],
            ...$fields,
        ]);
    }

    /**
     * The other parts the page reads for a caller who holds every permission.
     *
     * @param  string  $id  The person's id.
     */
    private function scriptParts(string $id): void
    {
        $this->api->answer('GET', '/api/v1/people/'.$id.'/recurringItems', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/people/'.$id.'/certificationHoldings', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/people/'.$id.'/noShows', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/registrationBlocks', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/people/'.$id.'/signInSessions', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/people/'.$id.'/personalTokens', 200, self::page([]));
    }

    /**
     * One ID check as the API answers it.
     *
     * @param  string  $type  Its document type.
     * @param  string  $relative  How long ago it was made.
     * @param  string  $checker  Who made it, by display name.
     * @return array<string, mixed>
     */
    private static function check(string $type, string $relative, string $checker = 'Sample Checker'): array
    {
        return [
            'id' => substr('Check'.md5($type.$relative), 0, 22),
            'etag' => '"r2829bdf15c43f83d237ba36e9d60c846"',
            'personId' => self::OTHER,
            'documentType' => $type,
            'checkedBy' => ['id' => self::CHECKER, 'etag' => '"re79a25f7a192c8a90b878c26a7e30ca5"', 'name' => $checker],
            'checkedAt' => self::at($relative),
        ];
    }

    /**
     * A day as the card shows it.
     *
     * @param  string  $relative  How long ago.
     */
    private static function day(string $relative): string
    {
        return (new \DateTimeImmutable(self::at($relative)))->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y');
    }

    /**
     * The ID check card, as the page draws it.
     *
     * @param  string  $html  The page.
     */
    private static function card(string $html): string
    {
        $start = strpos($html, '<section class="card" aria-labelledby="identityChecksTitle"');
        self::assertNotFalse($start, 'The page draws the ID check card.');

        return substr($html, $start, (int) strpos($html, '</section>', $start) - $start);
    }

    public function test_the_card_says_not_checked_and_check_id_opens_its_form_in_a_modal(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckView, PermissionKey::MembersIdentityCheckMineView, PermissionKey::MembersIdentityCheckCreate);
        $this->api->answer('GET', self::PERSON, 200, self::withChecks([]));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('<h2 class="card-title" id="identityChecksTitle">ID check</h2>', $card);
        $this->assertStringContainsString('Not checked.', $card);
        $this->assertStringContainsString('href="http://localhost'.self::FORM.'" data-mh-modal id="checkIdentityOpen" data-mh-target="'.ShowPerson::IDENTITY.'" data-testid="checkIdentity">Check ID</a>', $card);
        $this->assertSame(['include' => 'agreements,identityChecks,certificationHoldings,messages'], $this->api->callsTo('GET', self::PERSON)[0]['query'], 'The checks are read with the person, in the one call.');
    }

    public function test_one_check_that_accepted_the_legal_name_names_its_type_day_and_checker(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckView, PermissionKey::MembersIdentityCheckMineView);
        $this->api->answer('GET', self::PERSON, 200, self::withChecks([self::check('drivingLicense', '-3 days')], ['legalNameLocked' => true]));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('Driving license · '.self::day('-3 days'), $card);
        $this->assertStringContainsString('Checked by Sample Checker', $card);
        $this->assertStringContainsString('The legal name was accepted by this check. Only an admin who may correct names changes it.', $card);
        $this->assertStringNotContainsString('earlierChecks', $card);
        $this->assertStringNotContainsString('Not checked.', $card);
    }

    public function test_several_checks_show_the_newest_and_each_earlier_one_on_its_own_line(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckView, PermissionKey::MembersIdentityCheckMineView);
        $this->api->answer('GET', self::PERSON, 200, self::withChecks([
            self::check('proofOfAddress', '-1 day', 'Third Checker'),
            self::check('passport', '-40 days'),
            self::check('idCard', '-400 days', 'Other Checker'),
        ]));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertStringContainsString('Proof of address · '.self::day('-1 day'), $card);
        $this->assertStringContainsString('Checked by Third Checker', $card);
        $this->assertSame(2, substr_count($card, 'data-testid="earlierCheck"'));
        $this->assertStringContainsString('Passport · '.self::day('-40 days').' · Sample Checker', $card);
        $this->assertStringContainsString('ID card · '.self::day('-400 days').' · Other Checker', $card);
        $this->assertStringNotContainsString('accepted by this check', $card, 'The legal name is not locked.');
    }

    public function test_every_control_of_the_card_is_drawn_for_the_view_permissions_alone(): void
    {
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckView], function (): void {
            $this->answerOtherSections(self::OTHER);
            $this->api->answer('GET', self::PERSON, 200, self::withChecks([self::check('passport', '-2 days')], [
                'legalNameLocked' => true,
                'included' => ['identityChecks' => self::page([self::check('passport', '-2 days')]), 'agreements' => self::page([])],
                'includable' => ['agreements', 'identityChecks'],
            ]));
            $this->scriptParts(self::OTHER);
        }, ['giveItem', 'grantCertification', 'toAccount', 'assignAccessCard', 'scansLink', 'changesToPerson', 'changesByPerson', 'discard', 'discardItem']);
    }

    public function test_without_the_permission_to_record_check_id_is_drawn_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckView, PermissionKey::MembersIdentityCheckMineView);
        $this->api->answer('GET', self::PERSON, 200, self::withChecks([]));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'checkIdentity');
    }

    public function test_without_the_permission_to_view_checks_the_card_is_left_out(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckCreate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));
        $this->get(self::PAGE)->assertOk()->assertDontSee('identityChecksTitle', false)->assertDontSee('data-testid="checkIdentity"', false);
    }

    public function test_on_ones_own_record_check_id_is_drawn_disabled_with_why(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', '/api/v1/people/'.self::ME, 200, self::withChecks([], [], self::ME));
        $this->scriptParts(self::ME);
        $this->answerOtherSections(self::ME);

        $card = self::card((string) $this->get('/admin/people/'.self::ME)->assertOk()->getContent());

        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled title="You can&#039;t check your own ID. Another person checks it." data-testid="checkIdentity">Check ID', $card);
        $this->assertStringNotContainsString('identityChecks/new', $card);
    }

    public function test_the_form_offers_the_legal_name_on_record_and_the_document_types(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckCreate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sam Sample', 'legalName' => 'Samira Sample', 'legalNameLocked' => false]));

        $form = $this->get(self::FORM)->assertOk();

        $form->assertSee('data-mh-modal-body', false)->assertSee('<h1 class="mh-modal__title" id="identityCheckTitle">Check Sam Sample&#039;s ID</h1>', false)
            ->assertSee('<input type="hidden" name="drawn[legalName]" value="Samira Sample">', false)
            ->assertSee('Check that the ID shows this name. Correct it here if it differs. Once it is recorded, only an admin who may correct names changes it.')
            ->assertSeeInOrder(['>Driving license</option>', '>ID card</option>', '>Passport</option>', '>Proof of address</option>'], false)
            ->assertSee('name="idempotencyKey"', false)->assertSee('>Record</button>', false);
        $this->assertMatchesRegularExpression('#id="identityCheck-legalName" name="legalName"\s+value="Samira Sample"[^>]*maxlength="200"#', (string) $form->getContent());
        $this->assertDoesNotMatchRegularExpression('#id="identityCheck-legalName"[^>]*disabled#', (string) $form->getContent());
    }

    public function test_saving_with_the_name_unchanged_sends_the_type_alone_with_its_key_and_says_it_was_recorded(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckCreate);
        $this->api->answer('POST', self::PERSON.'/identityChecks', 201, self::check('drivingLicense', '-1 minute'));
        $key = str_repeat('a', 32);

        $this->post(self::PAGE.'/identityChecks', ['documentType' => 'drivingLicense', 'legalName' => 'Samira Sample', 'drawn' => ['legalName' => 'Samira Sample'], 'idempotencyKey' => $key])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'ID check recorded.');

        $sent = $this->api->callsTo('POST', self::PERSON.'/identityChecks');
        $this->assertSame([['documentType' => 'drivingLicense']], array_column($sent, 'body'));
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
    }

    public function test_a_changed_name_is_sent_with_a_government_id_and_never_with_an_address_document(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckCreate);
        $this->api->answer('POST', self::PERSON.'/identityChecks', 201, self::check('passport', '-1 minute'));
        $this->api->answer('POST', self::PERSON.'/identityChecks', 201, self::check('proofOfAddress', '-1 minute'));

        $this->post(self::PAGE.'/identityChecks', ['documentType' => 'passport', 'legalName' => 'Samira Q Sample', 'drawn' => ['legalName' => 'Samira Sample']])->assertRedirect('http://localhost'.self::PAGE);
        $this->post(self::PAGE.'/identityChecks', ['documentType' => 'proofOfAddress', 'legalName' => 'Samira Q Sample', 'drawn' => ['legalName' => 'Samira Sample']])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame([
            ['documentType' => 'passport', 'legalName' => 'Samira Q Sample'],
            ['documentType' => 'proofOfAddress'],
        ], array_column($this->api->callsTo('POST', self::PERSON.'/identityChecks'), 'body'));
    }

    public function test_a_refusal_is_drawn_in_the_modal_at_the_field_it_names(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckCreate);
        $words = "You can't change a legal name that an earlier ID check accepted. An admin can change it.";
        $this->api->answer('POST', self::PERSON.'/identityChecks', 422, self::refusal('legalNameLocked', $words, ['legalName' => $words]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['legalName' => 'Samira Sample', 'legalNameLocked' => false]));

        $this->post(self::PAGE.'/identityChecks', ['documentType' => 'idCard', 'legalName' => 'Samira Q Sample', 'drawn' => ['legalName' => 'Samira Sample']])
            ->assertRedirect('http://localhost'.self::FORM);
        $form = $this->get(self::FORM)->assertOk();

        $form->assertSee('data-mh-modal-refusal', false)
            ->assertSee('<div class="invalid-feedback" id="identityCheck-legalName-error">You can&#039;t change a legal name that an earlier ID check accepted. An admin can change it.</div>', false)
            ->assertSee('value="Samira Q Sample"', false)->assertSee('<option value="idCard" selected>ID card</option>', false);
    }

    public function test_on_a_locked_name_the_form_draws_it_disabled_and_sends_none(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersIdentityCheckCreate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['legalName' => 'Samira Sample', 'legalNameLocked' => true]));

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="identityCheck-legalName" name="legalName"\s+value="Samira Sample"[^>]*disabled#', $html);
        $this->assertStringContainsString('<div class="form-hint" id="identityCheck-legalName-hint">'.self::LOCKED_HINT.'</div>', $html);
        $this->assertStringNotContainsString('name="drawn[legalName]"', $html);
    }

    public function test_the_head_marks_a_locked_legal_name(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sam', 'legalName' => 'Samira Sample', 'legalNameLocked' => true]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sam', 'legalName' => 'Samira Sample', 'legalNameLocked' => false]));

        $this->get(self::PAGE)->assertOk()->assertSee('Legal name: Samira Sample <span class="badge bg-success-lt" data-testid="legalNameChecked">ID checked</span>', false);
        $this->get(self::PAGE)->assertOk()->assertSee('Legal name: Samira Sample')->assertDontSee('legalNameChecked', false);
    }

    public function test_the_form_on_a_locked_name_asks_a_reason_and_sends_it_with_the_name(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit, PermissionKey::MembersIdentityCheckView, PermissionKey::MembersIdentityCheckMineView);
        $this->api->answer('GET', self::PERSON, 200, self::withChecks([self::check('passport', '-5 days')], ['legalName' => 'Samira Sample', 'legalNameLocked' => true]));
        $this->api->answer('PUT', self::PERSON.'/legalName', 200, self::person(self::OTHER, ['legalName' => 'Samira Newname']));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->patch(self::PAGE, ['legalName' => 'Samira Newname', 'reason' => 'Married.', 'drawn' => ['legalName' => 'Samira Sample'], 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost'.self::PAGE);

        $this->assertContains('identityChecks', explode(',', (string) ($this->api->callsTo('GET', self::PERSON)[0]['query']['include'] ?? '')), 'The page reads the checks with the person.');
        $this->assertStringContainsString('<div class="form-hint" id="details-legalName-hint">Accepted by an ID check on '.self::day('-5 days').'.</div>', $html);
        $this->assertMatchesRegularExpression('#<label class="form-label" for="details-reason">Reason</label>\s+<input type="text" class="form-control" id="details-reason" name="reason"\s+value=""\s+autocomplete="off"\s+maxlength="500"#', $html);
        $this->assertStringContainsString('<div class="form-hint" id="details-reason-hint">Say why the legal name changes.</div>', $html);
        $this->assertSame([['legalName' => 'Samira Newname', 'reason' => 'Married.']], array_column($this->api->callsTo('PUT', self::PERSON.'/legalName'), 'body'));
    }

    public function test_the_form_draws_the_servers_refusal_of_a_missing_reason_at_the_reason(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit);
        $this->api->answer('PUT', self::PERSON.'/legalName', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['reason' => 'Say why the legal name changes.']));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['legalName' => 'Samira Sample', 'legalNameLocked' => true]));

        $this->patch(self::PAGE, ['legalName' => 'Samira Newname', 'reason' => ' ', 'drawn' => ['legalName' => 'Samira Sample'], 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost'.self::PAGE);
        $form = $this->get(self::PAGE)->assertOk();

        $this->assertSame([['legalName' => 'Samira Newname']], array_column($this->api->callsTo('PUT', self::PERSON.'/legalName'), 'body'), 'A blank reason is not sent.');
        $form->assertSee('<div class="invalid-feedback" id="details-reason-error">Say why the legal name changes.</div>', false)
            ->assertSee('<div class="form-hint" id="details-legalName-hint">Accepted by an ID check.</div>', false);
    }

    public function test_the_form_on_ones_own_locked_record_draws_the_legal_name_disabled_with_why(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', '/api/v1/people/'.self::ME, 200, self::withChecks([self::check('passport', '-5 days')], ['legalName' => 'Me Legal', 'legalNameLocked' => true], self::ME));
        $this->answerOtherSections(self::ME);

        $html = InPlace::part((string) $this->get('/admin/people/'.self::ME)->assertOk()->getContent(), 'personDetails');

        $this->assertMatchesRegularExpression('#id="details-legalName" name="legalName"\s+value="Me Legal"[^>]*disabled#', $html);
        $this->assertStringContainsString('<div class="form-hint" id="details-legalName-hint">You can\'t change your own legal name after your ID check. Another admin can.</div>', $html);
        $this->assertStringNotContainsString('name="reason"', $html);
        $this->assertStringNotContainsString(NoPermission::WORDS, $html);
        $this->assertMatchesRegularExpression('#id="details-dateOfBirth" name="dateOfBirth"[^>]*disabled#', $html);
        $this->assertStringContainsString('You can\'t change your own date of birth. Another admin can.', $html);
        $this->assertStringContainsString('You can\'t set your own private photo. Another admin can.', $html);
    }
}
