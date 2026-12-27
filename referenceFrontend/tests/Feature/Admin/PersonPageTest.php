<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\CreatePerson;
use App\Http\Controllers\Admin\People\PersonMessagesReader;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\IncludedPages;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers;

/**
 * A person's page as an admin reads it: the Overview with a card for each thing that reads, whose one button opens a
 * form of its own, and the Messages section, the page reading only what it draws when it opens, each act offered only
 * to a caller the API says may use it, and each refusal shown in the API's words (ADM-2, MEM-21, SLK-2, MIG-29, AUD-7,
 * MSG-8, API-25).
 */
final class PersonPageTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    /** Where an act of the Messages section leads back to: the page, at the section. */
    private const string MESSAGES = '/admin/people/'.self::OTHER.'#messages';

    private const string TRANSPORT = 'ChatChat';

    public function test_the_page_asks_only_for_what_its_sections_draw_when_it_opens(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['householdId' => 'HouseHou', 'contactPoints' => [self::chatPoint()], 'household' => ['id' => 'HouseHou', 'etag' => '"rfc44ea86b6fcf74434f526af21655604"', 'payer' => ['id' => self::OTHER, 'etag' => '"r31bf57d709879d129fd52a9d829b0685"', 'name' => 'Sample Person'], 'people' => [['id' => self::OTHER, 'etag' => '"r31bf57d709879d129fd52a9d829b0685"', 'name' => 'Sample Person']], 'plan' => null], 'roles' => [], 'memberships' => [], ...self::included([])]));
        $this->api->respond('GET', self::PERSON.'/recurringItems', 200, self::page([]));
        $this->api->respond('GET', self::PERSON.'/signInSessions', 200, self::page([]));
        $this->api->respond('GET', self::PERSON.'/personalTokens', 200, self::page([]));
        $this->answerOtherSections(self::OTHER);

        $page = $this->get(self::PAGE)->assertOk();

        $asked = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls);
        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET /api/v1/organization',
            'GET /api/v1/people/'.self::OTHER,
            'GET /api/v1/people/'.self::OTHER.'/account',
            'GET /api/v1/people/'.self::OTHER.'/recoveryCases',
            'GET /api/v1/people/'.self::OTHER.'/creditPayoutOrders',
            'GET /api/v1/settings',
            'GET /api/v1/people/'.self::OTHER.'/activity',
        ], $asked, 'No later page of the messages, chat services, people or audit entries are read when the page opens, and every list a card draws comes with the person or the account.');
        $this->assertSame(['include' => 'agreements,identityChecks,affiliations,messages,note,recurringItems,requirements,signInSessions,personalTokens,certificationHoldings,accessCards,badgeEnrollments,registrations,noShows,registrationBlocks,violations'], $this->api->callsTo('GET', self::PERSON)[0]['query']);
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
    }

    public function test_the_overview_draws_a_card_for_each_thing_each_with_its_one_button_and_no_form_with_fields(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'signInAddress' => 'signs@example.org', 'secondFactorSetUp' => true, 'inChargeElsewhere' => true, 'importedAt' => self::at('-2 hours'),
            'emailConfirmed' => false, 'roles' => [], 'memberships' => [],
            'household' => ['id' => 'HouseHou', 'etag' => '"rfc44ea86b6fcf74434f526af21655604"', 'payer' => ['id' => self::THIRD, 'etag' => '"r15985c63e1c6cbf672432b38b80ef4cb"', 'name' => 'The Payer'], 'people' => [['id' => self::OTHER, 'etag' => '"r31bf57d709879d129fd52a9d829b0685"', 'name' => 'Sample Person']], 'plan' => ['id' => 'Planan01', 'etag' => '"ra7793ccd8b15242824471acee7188626"', 'name' => 'Sample plan']],
            ...self::included([]),
        ]));
        $this->api->respond('GET', self::PERSON.'/recurringItems', 200, self::page([]));
        $this->api->respond('GET', self::PERSON.'/signInSessions', 200, self::page([]));
        $this->api->respond('GET', self::PERSON.'/personalTokens', 200, self::page([]));
        $this->answerOtherSections(self::OTHER);

        $page = $this->get(self::PAGE)->assertOk();
        $html = PersonPageAnswers::section((string) $page->getContent(), PersonSections::OVERVIEW);

        $page->assertSeeInOrder(['data-testid="sectionOverview"', 'data-testid="memberships"', 'data-testid="agreements"', 'data-testid="guardians"', 'data-testid="recurringItems"', 'data-testid="household"', 'data-testid="sectionBilling"', 'data-testid="sectionDetails"', 'data-testid="details"', 'data-testid="sectionAccount"', 'data-testid="signIn"', 'data-testid="roles"', 'data-testid="importRefresh"', 'data-testid="sectionActivity"'], false);
        $this->assertStringNotContainsString('data-testid="history"', $html);
        $page->assertDontSee('data-testid="editDetails"', false);
        $page->assertSee('data-mh-modal data-mh-page data-testid="assignMembership">Assign membership</a>', false);
        $page->assertSee('href="http://localhost'.self::PAGE.'/sign-in-address/new" data-mh-modal data-mh-target="'.ShowPerson::SIGN_IN.'" data-testid="changeSignIn">Change email</a>', false);
        $page->assertSee('href="http://localhost/admin/roles/people/'.self::OTHER.'">Manage roles</a>', false);
        $page->assertSee('href="http://localhost'.self::PAGE.'/guardians/new" data-mh-modal data-mh-target="'.ShowPerson::GUARDIANS.'" data-testid="addGuardian">Add guardian</a>', false);
        $page->assertSee('Import now');
        $this->assertStringNotContainsString('Changes to this person', $html);
        $page->assertSeeInOrder(['Payer', 'The Payer', 'Plan', 'Sample plan', 'People', 'Sample Person']);
        $page->assertSee('Resend confirmation email')->assertSee('Imported');
        $this->assertMatchesRegularExpression('#<h1 class="page-title">Sample Person</h1>.*data-testid="sectionLinks".*>Overview<.*>Billing<.*>Access<.*>Messages<.*>Details<#s', (string) $page->getContent());
        foreach (['name="newAddress"', 'name="idTypeSeen"', 'name="account"', 'name="pluginId"', 'name="email"', 'name="name"', 'name="find"', 'name="postalAddress'] as $field) {
            $this->assertStringNotContainsString($field, $html, 'No form with fields is drawn on the page: '.$field);
        }
        foreach (['Messages go to', 'Find another person', 'managed in the system you are importing from', 'Lift the suspension', 'Who suspended them', 'The whole history', 'What they did', 'Nowhere yet', 'Their account'] as $gone) {
            $page->assertDontSee($gone);
        }
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_the_head_carries_the_photo_the_email_and_the_phone_and_message_and_the_household_stands_in_the_overview(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'emailConfirmed' => false, 'roles' => [], 'memberships' => [],
            'household' => ['id' => 'HouseHou', 'etag' => '"rfc44ea86b6fcf74434f526af21655604"', 'payer' => ['id' => self::THIRD, 'etag' => '"r15985c63e1c6cbf672432b38b80ef4cb"', 'name' => 'The Payer'], 'people' => [['id' => self::OTHER, 'etag' => '"r31bf57d709879d129fd52a9d829b0685"', 'name' => 'Sample Person']], 'plan' => null],
            ...self::included([]),
        ]));
        $this->answerOtherSections(self::OTHER);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $head = InPlace::part($html, ShowPerson::HEAD);
        $message = self::PAGE.'/admin-messages/new" data-mh-modal data-mh-target="'.PersonMessagesReader::MESSAGES.'"';

        $this->assertMatchesRegularExpression('#data-testid="recordPicture"><span class="mh-form-photo mh-form-photo--none" aria-hidden="true" data-testid="headPhotoNone">.*<h1 class="page-title">Sample Person</h1>.*data-testid="recordFacts">#s', $head, 'The kit\'s mark for a person stands at the left of the name, the facts under it.');
        $this->assertMatchesRegularExpression('#data-testid="headEmail">.*<a href="mailto:sample@example.org">sample@example.org</a> <span[^>]*data-testid="headEmailNotConfirmed">Email not confirmed</span>#s', $head);
        $this->assertStringContainsString('<a href="tel:+15555550100">+15555550100</a>', $head);
        $this->assertMatchesRegularExpression('#data-testid="recordButtons">\s*<a class="btn btn-outline-primary btn-sm" href="http://localhost'.preg_quote($message, '#').' data-testid="headMessage">Message</a>\s*</div>\s*<details[^>]*data-testid="more"#', $html, 'Message stands before More, opening the same form as the Messages card.');
        $this->assertStringContainsString('class="dropdown-item mh-record-head__narrow" href="http://localhost'.$message.' data-testid="headMessageItem">Message</a>', $html, 'On a narrow screen it is a line of More.');
        $this->assertStringContainsString('data-testid="household"', PersonPageAnswers::section($html, PersonSections::OVERVIEW), 'The Household card stands in the Overview tab.');
        $this->assertStringContainsString(ShowPerson::HEAD, ShowPerson::SIGN_IN, 'A change of the sign-in email redraws the head, whose facts show the email.');
    }

    public function test_a_caller_who_may_only_view_the_person_is_drawn_each_act_disabled_and_the_page_reads_nothing_else(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'emailConfirmed' => false, 'contactPoints' => [self::chatPoint()]]));

        $page = $this->get(self::PAGE)->assertOk();

        foreach (['save', 'changeSignIn', 'addGuardian', 'importNow', 'emailLink', 'suspend', 'merge'] as $disabled) {
            self::assertControlDisabled($page, $disabled);
        }
        self::assertControlDisabled($page, 'untieChat');
        $page->assertDontSee('Reset second factor');
        $page->assertSee('data-testid="details"', false)->assertSee('data-testid="signIn"', false)->assertSee('Not set up');
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/organization', self::PERSON], array_column($this->api->calls, 'path'));
    }

    public function test_each_section_draws_every_act_disabled_for_a_caller_who_may_only_view_the_person(): void
    {
        $agreements = ['agreements' => self::page([['etag' => '"r4849f99ed95cb13108ad93328bf0e8cd"', 'personId' => self::OTHER, 'documentId' => 'liabc48a', 'title' => 'Liability waiver', 'currentVersionNumber' => 1, 'asked' => true, 'current' => true, 'stillToSign' => [], 'signers' => ['person'], 'signAgainBy' => null,
            'signatures' => [['id' => 'SignSign', 'etag' => '"r3e6627fba51ae09820b57397fee3311a"', 'personId' => self::OTHER, 'documentId' => 'liabc48a', 'versionNumber' => 1, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'paper', 'credentialType' => null, 'nameAsSigned' => 'Sample Person', 'signedAt' => self::at('-3 days'), 'voided' => false, 'hasScan' => false, 'counts' => true]]]])];
        foreach ([false, true] as $suspended) {
            $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView], function () use ($agreements, $suspended): void {
                $this->answerOtherSections(self::OTHER);
                $this->withSession([CreatePerson::LOOKS_LIKE_KEY => [['id' => self::THIRD, 'name' => 'Looks Alike']]]);
                $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
                    'suspended' => $suspended, 'secondFactorSetUp' => true, 'inChargeElsewhere' => true, 'emailConfirmed' => false, 'roles' => [],
                    'memberships' => [self::membership('MembMemb')],
                    'guardians' => [['id' => self::THIRD, 'etag' => '"r15985c63e1c6cbf672432b38b80ef4cb"', 'name' => 'Sample Guardian', 'email' => null, 'phone' => null]],
                    ...self::included($agreements),
                ]));
                $this->api->respond('GET', self::PERSON.'/recurringItems', 200, self::page([]));
                $this->api->respond('GET', self::PERSON.'/noShows', 200, self::page([]));
                $this->api->respond('GET', '/api/v1/registrationBlocks', 200, self::page([]));
                $this->api->respond('GET', self::PERSON.'/signInSessions', 200, self::page([]));
                $this->api->respond('GET', self::PERSON.'/personalTokens', 200, self::page([]));
            }, ['giveItem', 'payOut', 'raiseInvoice', 'grantCertification', 'assignAccessCard', 'scansLink', 'changesToPerson', 'changesByPerson', 'recordViolation', 'discard', 'discardItem']);
        }
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView], function (): void {
            $this->answerOtherSections(self::OTHER);
            $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()], ...self::included(['messages' => self::page([])])]));
        }, ['giveItem', 'recordPaper', 'changeSignIn', 'endAllSignIns', 'payOut', 'raiseInvoice', 'grantCertification', 'assignAccessCard', 'scansLink', 'changesToPerson', 'changesByPerson', 'recordViolation', 'discard', 'discardItem']);
    }

    public function test_the_acts_behind_an_are_you_sure_box_are_drawn_disabled_for_a_caller_without_their_permission(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'guardians' => [['id' => self::THIRD, 'etag' => '"r15985c63e1c6cbf672432b38b80ef4cb"', 'name' => 'Sample Guardian', 'email' => null, 'phone' => null]]]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));

        $page = $this->get(self::PAGE)->assertOk();
        $suspended = $this->get(self::PAGE)->assertOk();
        $messages = $this->get(self::PAGE)->assertOk();

        foreach (['suspend', 'resetSecondFactor', 'removeGuardian'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        self::assertControlDisabled($suspended, 'reinstate');
        self::assertControlDisabled($messages, 'untieChat');
        $page->assertDontSee('Suspend Sample Person?')->assertDontSee('Reinstate');
    }

    public function test_edit_details_draws_the_date_of_birth_and_the_contact_details_disabled_for_a_caller_who_may_not_change_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        foreach (['dateOfBirth', 'email', 'phone', 'postalAddress[city]', 'emergencyContact[name]'] as $field) {
            $this->assertMatchesRegularExpression('/name="'.preg_quote($field, '/').'"[^>]* disabled/', $html, $field.' is drawn disabled.');
        }
        $this->assertStringNotContainsString('name="drawn[email]"', $html, 'The form sends nothing of the contact details it cannot change.');
    }

    public function test_a_caller_who_may_change_the_person_and_correct_the_date_of_birth_finds_it_enabled_beside_the_names(): void
    {
        $this->holding(PermissionKey::MembersPersonEdit, PermissionKey::MembersDateOfBirthEdit);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['dateOfBirth' => null]));

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('data-mh-record-save data-testid="save">Save</button>', false);
        $html = (string) $page->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*name="dateOfBirth"/', $html, 'The date of birth is drawn, though the read gave none.');
        $this->assertDoesNotMatchRegularExpression('/name="dateOfBirth"[^>]* disabled/', $html, 'The date of birth is enabled.');
        $this->assertDoesNotMatchRegularExpression('/name="displayName"[^>]* disabled/', $html, 'The display name is enabled.');
        $this->assertMatchesRegularExpression('/name="legalName"[^>]* disabled/', $html, 'The legal name, a permission of its own, is drawn disabled.');
    }

    public function test_a_caller_who_may_correct_the_date_of_birth_but_not_change_the_person_finds_it_drawn_disabled(): void
    {
        $this->holding(PermissionKey::MembersDateOfBirthEdit);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['dateOfBirth' => null]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*name="dateOfBirth"/', $html, 'The date of birth is drawn, though the read gave none.');
        $this->assertMatchesRegularExpression('/name="dateOfBirth"[^>]* disabled/', $html, 'The date of birth is saved by the person\'s change, which the caller may not make.');
        foreach (['legalName', 'displayName', 'email', 'phone'] as $field) {
            $this->assertMatchesRegularExpression('/name="'.$field.'"[^>]* disabled/', $html, $field.' is drawn disabled.');
        }
    }

    public function test_a_person_with_no_sign_in_is_offered_add_sign_in_email(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="signsInWith">None</dd>', false)->assertSee('>Add sign-in email</a>', false);
    }

    public function test_a_person_who_signs_in_reads_their_sign_in_email_on_the_sign_in_card_and_the_form_holds_no_separate_address(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'Sample@example.org', 'secondFactorSetUp' => true, 'emailConfirmed' => true]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $details = InPlace::part($html, 'personDetails');
        $this->assertMatchesRegularExpression('#Email for messages</label>\s*<input[^>]*name="email"[^>]*value=""#', $details, 'An address set that is the sign-in address in another case of letters is no separate address.');
        $this->assertStringNotContainsString('Sample@example.org', $details, 'The sign-in address is never a field of the form.');
        $this->assertStringNotContainsString('data-testid="emailState"', $details, 'An empty field says nothing of whether it is confirmed.');
        $signIn = InPlace::part($html, 'personSignIn');
        $this->assertStringContainsString('<dt>Sign-in email</dt>', $signIn);
        $this->assertStringContainsString('data-testid="signsInWith">Sample@example.org <span class="badge bg-success-lt" data-testid="emailConfirmed">Confirmed</span></dd>', $signIn, 'The Sign-in card draws the address they sign in with, and, as it is their only address, whether it is confirmed.');
        $this->assertStringContainsString('data-testid="changeSignIn">Change email</a>', $signIn);
    }

    public function test_the_form_of_a_person_who_signs_in_holds_email_for_messages_with_whether_it_is_confirmed_and_emptied_it_sends_none(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => true, 'emailConfirmed' => false]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'sample@example.org', 'secondFactorSetUp' => true]));
        $this->api->respond('PATCH', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => true]));

        $separate = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');
        $none = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');

        $this->assertMatchesRegularExpression('#Email for messages</label>\s*<input[^>]*name="email"[^>]*value="sample@example.org"#', $separate);
        $this->assertMatchesRegularExpression('#name="email"[^>]*value="sample@example.org".*data-testid="emailNotConfirmed">Email not confirmed</span>#s', $separate, 'The address for messages says it is not confirmed.');
        $this->assertStringContainsString('Leave empty to send messages to the email they sign in with.', $separate);
        $this->assertStringNotContainsString('signs@example.org', $separate, 'The sign-in address is never a field of the form.');
        $this->assertStringNotContainsString('Resend confirmation email', $separate, 'No press stands inside the form.');
        $this->assertMatchesRegularExpression('#Email for messages</label>\s*<input[^>]*name="email"[^>]*value=""#', $none, 'Empty where they have no separate address.');
        $this->assertStringContainsString('name="drawn[email]" value=""', $none);

        $address = ['lines' => ['', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''];
        $contact = ['name' => '', 'phone' => '', 'relationship' => ''];
        $drawn = ['displayName' => 'Sample Person', 'email' => 'sample@example.org', 'phone' => '+15555550100', 'postalAddress' => $address, 'emergencyContact' => $contact];
        $this->patch(self::PAGE, [...$drawn, 'email' => '', 'drawn' => $drawn, 'etag' => self::PERSON_TAG])->assertSessionHas('admin.done', 'Person saved');

        $this->assertSame(['email' => null], $this->api->callsTo('PATCH', self::PERSON)[0]['body'], 'Emptied, the separate address is taken away.');
    }

    public function test_an_admin_not_given_the_sign_in_address_finds_email_with_whether_it_is_confirmed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        foreach ([true, false] as $confirmed) {
            $this->api->always('GET', self::PERSON, 200, array_diff_key(self::person(self::OTHER, ['emailConfirmed' => $confirmed]), ['signInAddress' => true, 'secondFactorSetUp' => true]));

            $form = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');

            $this->assertMatchesRegularExpression('#>Email</label>\s*<input[^>]*name="email"[^>]*value="sample@example.org"#', $form);
            $this->assertStringContainsString('data-testid="'.($confirmed ? 'emailConfirmed' : 'emailNotConfirmed').'">', $form, 'The address given is drawn with whether it is confirmed.');
            $this->assertStringNotContainsString('Email for messages', $form);
            $this->assertStringNotContainsString('Leave empty to send messages', $form);
        }
    }

    public function test_a_sign_in_address_is_given_from_its_own_form_through_a_reauthentication_with_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/changeSignInAddress', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 201, ['id' => 'ZqZqZq01', 'etag' => '"rb07370d4ea02adb150208184f83638a5"', 'action' => 'Give a sign-in address.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/ZqZqZq01/answers', 204);
        $this->api->respond('POST', self::PERSON.'/changeSignInAddress', 202);

        $form = $this->get(self::PAGE.'/sign-in-address/new')->assertOk();
        $form->assertSeeInOrder(['Photo ID type', 'data-testid="tokensKeepWorking">Their personal access tokens keep working.</p>', 'Send'], false);
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $found), 'The form carries an idempotency key it drew.');
        $key = $found[1] ?? '';
        $this->from(self::PAGE)->post(self::PAGE.'/sign-in-address', ['newAddress' => 'given@example.org', 'idTypeSeen' => 'Driver license', 'idempotencyKey' => $key])
            ->assertRedirect(self::PAGE);
        $asked = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertSame(['operationId' => 'changeSignInAddressForPerson', 'pathParameters' => ['personId' => self::OTHER]], $asked);
        $drawn = $this->get(self::PAGE)->assertOk()->assertSee('data-testid="confirmDialog"', false);
        $this->assertSame(1, preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $drawn->getContent(), $state));
        $this->post(self::PAGE.'/sign-in-address', [Reauthentications::STATE_FIELD => $state[1] ?? '', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('http://localhost'.self::PAGE)
            ->assertSessionHas('admin.done', 'Confirmation sent');

        $calls = $this->api->callsTo('POST', self::PERSON.'/changeSignInAddress');
        $this->assertCount(2, $calls);
        $this->assertSame(['newAddress' => 'given@example.org', 'idTypeSeen' => 'Driver license'], $calls[1]['body']);
        $this->assertSame([$key, $key], [$calls[0]['headers']['Idempotency-Key'], $calls[1]['headers']['Idempotency-Key']], 'The sending after the reauthentication carries the same key.');
        $form->assertSee('data-mh-modal-body', false)->assertSee('<h1 class="mh-modal__title" id="signInAddressTitle">Add sign-in email</h1>', false)->assertSee('Photo ID type')->assertSee('>Send</button>', false);
        self::assertEveryFormCarriesTheToken($form);
        self::assertNothingInline($form);
    }

    public function test_a_sign_in_address_the_api_refuses_comes_back_to_its_form_in_the_modal_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'old@example.org']));
        $this->api->respond('POST', self::PERSON.'/changeSignInAddress', 403, self::refusal('roleHolder', 'For a person who holds a role, a system admin changes the sign-in address.'));
        $form = self::PAGE.'/sign-in-address/new';

        $this->from($form)->post(self::PAGE.'/sign-in-address', ['newAddress' => 'new@example.org', 'idTypeSeen' => 'Passport', 'idempotencyKey' => str_repeat('ab', 16)], [RespondToModal::HEADER => '1'])
            ->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();

        $again->assertSee('data-mh-modal-refusal', false)->assertSee('For a person who holds a role, a system admin changes the sign-in address.')->assertSee('data-code="roleHolder"', false);
        $again->assertSee('value="new@example.org"', false)->assertSee('value="Passport"', false)->assertSee('Change email');
    }

    public function test_after_a_sending_whose_outcome_is_not_known_the_form_keeps_its_idempotency_key_and_otherwise_draws_a_new_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/changeSignInAddress', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->respond('POST', self::PERSON.'/changeSignInAddress', 400, self::refusal('invalidArgument', 'Some of what was entered needs another look.', ['newAddress' => 'This is not an email address.']));
        $sent = str_repeat('cd', 16);
        $form = self::PAGE.'/sign-in-address/new';

        $this->post(self::PAGE.'/sign-in-address', ['newAddress' => 'given@example.org', 'idTypeSeen' => 'Passport', 'idempotencyKey' => $sent])->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();
        $this->post(self::PAGE.'/sign-in-address', ['newAddress' => 'not an address', 'idTypeSeen' => 'Passport', 'idempotencyKey' => $sent])->assertRedirect('http://localhost'.$form);
        $afterFault = $this->get($form)->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('The system cannot answer just now.');
        $afterFault->assertDontSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('This is not an email address.');
    }

    public function test_each_form_and_tab_of_a_person_the_caller_may_not_see_is_the_apis_refusal(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->always('GET', self::PERSON, 404, self::refusal('notFound', 'That was not found.'));

        $this->get(self::PAGE)->assertNotFound()->assertSee('That was not found.');
        foreach (['/sign-in-address/new', '/chat-accounts/new', '/guardians/new?search=adult', '/merges/find?search=adult'] as $path) {
            $this->get(self::PAGE.$path)->assertNotFound()->assertSee('That was not found.');
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'), 'The roll is not searched for a person not found.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/chatTransports'));
    }

    public function test_the_messages_section_reads_the_messages_with_the_person_and_shows_them_and_the_channels(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView, PermissionKey::MessagesChatAccountEdit, PermissionKey::MessagesChatAccountDelete, PermissionKey::MessagesChatTransportView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'contactPoints' => [
                ['channel' => 'email', 'plugin' => null, 'address' => 'sample@example.org', 'working' => false, 'suppressionReason' => 'bounced', 'linkedBy' => null],
                self::chatPoint(),
            ],
            ...self::included(['messages' => self::page([
                ['id' => 'MessageM', 'etag' => '"ra6b9b61048505b015dd6ea3aa6111696"', 'person' => ['id' => 'PersPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'registrationId' => null, 'broadcast' => null, 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-4 days'), 'state' => 'sent', 'test' => true],
                ['id' => 'Messag02', 'etag' => '"rd8059466b450a75253ec63a566d25c4a"', 'person' => ['id' => 'PersPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'registrationId' => null, 'broadcast' => null, 'notificationKey' => 'membership.renewed', 'channel' => 'chatDirectMessage', 'sentAt' => self::at('-3 days'), 'state' => 'failed', 'test' => false],
            ], 'pageTwo')]),
        ]));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame(['include' => 'agreements,identityChecks,affiliations,messages,recurringItems,certificationHoldings,accessCards,badgeEnrollments,registrations,noShows,registrationBlocks,violations'], $this->api->callsTo('GET', self::PERSON)[0]['query']);
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/organization', self::PERSON], array_column($this->api->calls, 'path'), 'The messages come with the person, and the chat services are read by the form, not the page.');
        $page->assertSeeInOrder(['data-testid="sectionMessages"', 'data-testid="messages"'], false);
        $page->assertSeeInOrder(['data-testid="messages"', 'From', 'Message', 'Channel', 'Sent', 'Status', 'System', 'Membership lapsed', 'Test', 'Email', 'Sent', 'System', 'Membership renewed', 'Chat message', 'Failed'], false);
        $page->assertSee('cursor=pageTwo', false)->assertDontSee('Sent by');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="testMessage"'));
        $page->assertSeeInOrder(['data-testid="channels"', 'Link chat account', 'Email: sample@example.org', 'Not working: bounced', 'Sample chat: U0SAMPLE01', 'Working', 'Linked by an admin', 'Unlink'], false);
        $page->assertSee('href="http://localhost'.self::PAGE.'/chat-accounts/new" data-mh-modal data-mh-target="'.PersonMessagesReader::CHANNELS.'" data-testid="linkChatAccount"', false);
        $page->assertSee('<details class="mh-confirm-action" id="untieChat-'.self::TRANSPORT.'"', false)->assertSee('Unlink U0SAMPLE01?');
        $page->assertSee('action="http://localhost'.self::PAGE.'/chat-accounts/'.self::TRANSPORT.'/removal"', false);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_a_later_page_of_the_messages_reads_ten_messages_from_their_list(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::included(['messages' => self::page([])])));
        $this->api->respond('GET', self::PERSON.'/messages', 200, self::page([['id' => 'MessageM', 'etag' => '"ra6b9b61048505b015dd6ea3aa6111696"', 'person' => ['id' => 'PersPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'registrationId' => null, 'broadcast' => null, 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-4 days'), 'state' => 'sent', 'test' => false]]));

        $this->get(self::PAGE.'?cursor=pageTwo')->assertOk()->assertSee('Membership lapsed');

        $this->assertSame([['cursor' => 'pageTwo', 'limit' => '10', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PERSON.'/messages'), 'query'));
    }

    public function test_a_message_of_a_broadcast_names_the_broadcast_as_a_link_to_its_page(): void
    {
        // The read names a message's broadcast only to a caller who may read broadcasts.
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView, PermissionKey::MessagesBroadcastView);
        $broadcastId = 'BroadcastBroadcastBroadcastBroadcast01';
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::included(['messages' => self::page([
            ['id' => 'MessageM', 'etag' => '"ra6b9b61048505b015dd6ea3aa6111696"', 'person' => ['id' => 'PersPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'registrationId' => null, 'broadcast' => ['id' => $broadcastId, 'etag' => '"r60f6fa42b92d807511e65af18c15b8e3"', 'name' => 'Open house <night>'], 'notificationKey' => null, 'channel' => 'email', 'sentAt' => self::at('-1 day'), 'state' => 'sent', 'test' => false],
            ['id' => 'Messag02', 'etag' => '"rd8059466b450a75253ec63a566d25c4a"', 'person' => ['id' => 'PersPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'registrationId' => null, 'broadcast' => null, 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-2 days'), 'state' => 'sent', 'test' => false],
        ])])));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Broadcast: <a href="http://localhost/admin/broadcasts/'.$broadcastId.'" data-testid="messageBroadcast">Open house &lt;night&gt;</a>', false);
        $page->assertSee('Membership lapsed');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="messageBroadcast"'));
    }

    public function test_messages_that_wait_say_to_confirm_it_is_you_ones_not_read_say_so_and_ones_not_offered_say_so_in_the_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => ['messages'], 'includeWaiting' => ['messages']]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => ['messages'], 'includeWaiting' => []]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));

        $waiting = $this->get(self::PAGE)->assertOk();
        $failed = $this->get(self::PAGE)->assertOk();
        $notOffered = $this->get(self::PAGE)->assertOk();

        $waiting->assertSeeInOrder(['data-testid="messages"', 'Confirm it is you to see this.'], false);
        $failed->assertSeeInOrder(['data-testid="messages"', 'This could not be read just now.'], false);
        $notOffered->assertSeeInOrder(['data-testid="messages"', 'data-testid="messagesClosed"'], false)->assertSee('data-testid="channels"', false);
        self::assertControlDisabled($notOffered, 'linkChatAccount');
        self::assertControlDisabled($notOffered, 'messagePerson');
    }

    public function test_the_messages_section_is_closed_where_the_read_gives_neither_the_messages_nor_the_channels(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $withNeither = self::person(self::OTHER);
        unset($withNeither['contactPoints']);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['unlinkedChatAccounts' => []]));
        $this->api->respond('GET', self::PERSON, 200, $withNeither);

        $open = PersonPageAnswers::section((string) $this->get(self::PAGE)->assertOk()->getContent(), PersonSections::MESSAGES);
        $closed = PersonPageAnswers::section((string) $this->get(self::PAGE)->assertOk()->getContent(), PersonSections::MESSAGES);

        $this->assertStringContainsString('data-testid="channels"', $open);
        $this->assertStringNotContainsString('data-testid="noPermission"', $open);
        $this->assertStringContainsString('data-testid="noPermission">', $closed);
        $this->assertStringContainsString(NoPermission::WORDS, $closed);
        $this->assertStringNotContainsString('data-testid="channels"', $closed);
    }

    public function test_a_chat_account_is_linked_from_its_own_form_at_a_service_that_takes_links_and_a_taken_one_comes_back_to_the_form(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesChatAccountEdit, PermissionKey::MessagesChatAccountDelete, PermissionKey::MessagesChatTransportView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->always('GET', '/api/v1/chatTransports', 200, self::page([
            self::chatTransport('OtherCha', 'Another chat', true),
            self::chatTransport(self::TRANSPORT, 'Sample chat', true),
            self::chatTransport('OffChatO', 'Disabled chat', false),
        ]));
        $this->api->respond('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->respond('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 409, self::refusal('chatAccountTaken', 'Another person already holds that chat account.'));
        $form = self::PAGE.'/chat-accounts/new';

        $page = $this->get($form)->assertOk();
        $this->post(self::PAGE.'/chat-accounts', ['pluginId' => self::TRANSPORT, 'account' => 'U0SAMPLE01', 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost'.self::MESSAGES)->assertSessionMissing('admin.done');
        $this->post(self::PAGE.'/chat-accounts', ['pluginId' => self::TRANSPORT, 'account' => 'U0SAMPLE02', 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();
        $this->post(self::PAGE.'/chat-accounts', ['account' => 'U0SAMPLE03', 'etag' => self::PERSON_TAG])->assertSessionHas('admin.refusal.fields.pluginId', 'Choose the chat service.');

        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/chatTransports')[0]['query']);
        $page->assertSee('data-mh-modal-body', false)->assertSee('Chat service')->assertSee('Account ID')->assertSee('>Link</button>', false);
        $this->assertMatchesRegularExpression('#<option value="'.self::TRANSPORT.'"\s*>Sample chat, replacing U0SAMPLE01</option>#', (string) $page->getContent());
        $page->assertSee('>Another chat</option>', false)->assertDontSee('Disabled chat');
        $again->assertSee('Another person already holds that chat account.')->assertSee('value="U0SAMPLE02"', false);
        $this->assertMatchesRegularExpression('#<option value="'.self::TRANSPORT.'"\s*selected#', (string) $again->getContent());
        $this->assertSame(['account' => 'U0SAMPLE01'], $this->api->callsTo('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT)[0]['body']);
        $this->assertSame(self::PERSON_TAG, $this->api->callsTo('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT)[0]['headers']['If-Match'] ?? null, 'A link goes with the person\'s tag the form was drawn with.');
        $page->assertSee('name="etag" value="'.e(self::PERSON_TAG).'"', false);
        $this->assertCount(2, $this->api->callsTo('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT), 'A form with no service reaches no address.');
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_link_over_a_change_made_since_is_refused_in_the_servers_words_and_keeps_the_tag_it_was_sent_with(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesChatAccountEdit, PermissionKey::MessagesChatAccountDelete, PermissionKey::MessagesChatTransportView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['etag' => '"r1111111111111111111111111111111a"']));
        $this->api->always('GET', '/api/v1/chatTransports', 200, self::page([self::chatTransport(self::TRANSPORT, 'Sample chat', true)]));
        $this->api->respond('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 412, self::refusal('changedSinceRead', 'Someone changed this person since you opened it.'));
        $form = self::PAGE.'/chat-accounts/new';

        $this->post(self::PAGE.'/chat-accounts', ['pluginId' => self::TRANSPORT, 'account' => 'U0SAMPLE01', 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();

        $again->assertSee('Someone changed this person since you opened it.')->assertSee('name="etag" value="'.e(self::PERSON_TAG).'"', false);
    }

    public function test_where_no_chat_service_takes_a_link_the_form_says_so_and_draws_no_form(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesChatAccountEdit, PermissionKey::MessagesChatAccountDelete, PermissionKey::MessagesChatTransportView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', '/api/v1/chatTransports', 200, self::page([self::chatTransport(self::TRANSPORT, 'Sample chat', false)]));

        $page = $this->get(self::PAGE.'/chat-accounts/new')->assertOk();

        $page->assertSee('data-testid="noChatTransport"', false)->assertSee('No chat service can link accounts right now.');
        $page->assertDontSee('data-mh-modal-body', false)->assertDontSee('name="account"', false);
    }

    public function test_a_chat_account_is_unlinked_from_the_messages_tab_and_a_refusal_is_shown_there(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesChatAccountEdit, PermissionKey::MessagesChatAccountDelete, PermissionKey::MessagesChatTransportView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->respond('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 204);
        $this->api->respond('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 404, self::refusal('notFound', 'That was not found.'));

        $this->post(self::PAGE.'/chat-accounts/'.self::TRANSPORT.'/removal')->assertRedirect('http://localhost'.self::MESSAGES)->assertSessionMissing('admin.done');
        $this->post(self::PAGE.'/chat-accounts/'.self::TRANSPORT.'/removal')->assertRedirect('http://localhost'.self::MESSAGES);

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-testid="channels"', 'data-code="notFound"'], false);
        $this->assertCount(2, $this->api->callsTo('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT));
    }

    public function test_each_way_a_chat_account_was_linked_reads_as_its_own_and_one_the_client_does_not_know_says_nothing(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [
            [...self::chatPoint(), 'plugin' => ['id' => 'ChatChat', 'etag' => '"r591b748cf3e7f61cc533f54a6f3876bb"', 'name' => 'Sample chat'], 'address' => 'U0BYHAND', 'linkedBy' => 'hand'],
            [...self::chatPoint(), 'plugin' => ['id' => 'Chatat02', 'etag' => '"r591b748cf3e7f61cc533f54a6f3876bb"', 'name' => 'Sample chat'], 'address' => 'U0BYMATCH', 'linkedBy' => 'match'],
            [...self::chatPoint(), 'plugin' => ['id' => 'Chatat03', 'etag' => '"r591b748cf3e7f61cc533f54a6f3876bb"', 'name' => 'Sample chat'], 'address' => 'U0BYIMPORT', 'linkedBy' => 'import'],
        ]]));
        $this->api->respondWithAValueAdded('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [[...self::chatPoint(), 'linkedBy' => 'laterWay']]]));

        $known = $this->get(self::PAGE)->assertOk();
        $unknown = $this->get(self::PAGE)->assertOk();

        $known->assertSeeInOrder(['U0BYHAND', 'Linked by an admin', 'U0BYMATCH', 'Matched by email', 'U0BYIMPORT', 'Imported']);
        $this->assertSame(3, substr_count((string) $known->getContent(), 'data-testid="linkedBy"'));
        $unknown->assertSee('U0SAMPLE01')->assertDontSee('data-testid="linkedBy"', false);
    }

    public function test_an_imported_person_is_brought_up_to_date_on_the_spot_and_a_run_under_way_is_refused(): void
    {
        // The answer's moment and the one the page is held to are read from one stopped clock, so a minute
        // that turns between them changes neither.
        $this->freezeTime();
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersImportRefreshCreate, PermissionKey::MembersImportRefreshView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'importedAt' => self::at('-2 hours')]));
        $this->api->respond('POST', self::PERSON.'/importRefreshes', 202, self::importRun());
        $this->api->respond('POST', self::PERSON.'/importRefreshes', 409, self::refusal('runInProgress', 'A run of this source is already under way.'));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/import-refresh')->assertSessionHas('admin.done', 'Import started')
            ->assertRedirect('http://localhost'.self::PAGE.'?refreshRun=RunRunRu');
        $this->post(self::PAGE.'/import-refresh')->assertRedirect('http://localhost'.self::PAGE);

        $page->assertSeeInOrder(['data-testid="importRefresh"', 'Import now', 'Details imported', self::shown('-2 hours')], false);
        $this->get(self::PAGE)->assertSee('A run of this source is already under way.')->assertSee('data-code="runInProgress"', false);
        $this->assertCount(2, $this->api->callsTo('POST', self::PERSON.'/importRefreshes'));
    }

    public function test_the_page_a_refresh_leads_to_shows_where_its_run_is_and_why_it_failed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersImportRefreshCreate, PermissionKey::MembersImportRefreshView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'importedAt' => self::at('-2 days')]));
        $run = self::PERSON.'/importRefreshes/RunRunRu';
        $this->api->respond('GET', $run, 200, self::importRun(['state' => 'running', 'startedAt' => self::at('-1 minute')]));
        $this->api->respond('GET', $run, 200, self::importRun(['state' => 'failed', 'startedAt' => self::at('-1 minute'), 'finishedAt' => self::at('now'), 'failure' => 'The import source did not answer.']));
        $this->api->respond('GET', $run, 404, self::refusal('notFound', 'That was not found.'));

        $running = $this->get(self::PAGE.'?refreshRun=RunRunRu')->assertOk();
        $failed = $this->get(self::PAGE.'?refreshRun=RunRunRu')->assertOk();
        $gone = $this->get(self::PAGE.'?refreshRun=RunRunRu')->assertOk();

        $running->assertSee('data-testid="refreshRun"', false)->assertSee('Running.');
        $failed->assertSee('class="alert alert-danger" role="status" data-testid="refreshRun"', false)->assertSee('Failed: The import source did not answer.');
        $gone->assertSee('That was not found.')->assertDontSee('data-testid="refreshRun"', false);
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="refreshRun"', false);
        $this->assertCount(3, $this->api->callsTo('GET', $run), 'The run is read only where the page names it.');
    }

    public function test_a_run_is_not_read_for_a_person_who_may_not_refresh_people(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true]));

        $this->get(self::PAGE.'?refreshRun=RunRunRu')->assertOk()->assertDontSee('data-testid="refreshRun"', false);

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/importRefreshes/RunRunRu'));
    }

    public function test_the_import_card_names_each_imported_membership_and_is_not_drawn_for_a_record_no_import_keeps(): void
    {
        // The answer's moment and the one the page is held to are read from one stopped clock, so a minute
        // that turns between them changes neither.
        $this->freezeTime();
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersImportRefreshCreate, PermissionKey::MembersImportRefreshView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [
            self::membership('MemberMe', ['inChargeElsewhere' => true, 'lastBroughtAt' => self::at('-3 hours')]),
            self::membership('Memb0002', ['inChargeElsewhere' => true, 'plan' => ['id' => 'Planan02', 'etag' => '"r678bfc362b4472295f1a26e849327175"', 'name' => 'Second plan']]),
        ]]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [self::membership('MemberMe')]]));

        $imported = $this->get(self::PAGE)->assertOk()->assertSee('data-testid="importRefresh"', false);
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="importRefresh"', false);

        $imported->assertSeeInOrder(['Sample plan imported', self::shown('-3 hours'), 'Second plan imported', 'Not yet']);
    }

    public function test_what_recurs_for_the_person_is_shown_where_the_admin_may_see_it_and_none_is_read_otherwise(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersRecurringItemView, PermissionKey::MembersRecurringItemMineView, PermissionKey::MembersRecurringItemCreate);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/recurringItems', 200, self::page([ItemAnswers::holding('holding', 'other', 'Sample Person')]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['Recurring', 'Assign item', 'Item', 'Unit', 'Status', 'Paid through', 'Next', 'Storage bin', '14, Rack B', 'Active']);
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'/recurring-items/new" data-mh-modal', false);
        $page->assertSee('href="http://localhost/admin/store/recurring/'.ItemAnswers::holding('holding', 'other', 'Sample Person')['id'].'"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/recurringItems'), 'The items come with the person.');
    }

    public function test_assign_item_is_drawn_disabled_for_an_admin_who_may_not_assign_items(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersRecurringItemView, PermissionKey::MembersRecurringItemMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/recurringItems', 200, self::page([]));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'giveItem');
    }

    public function test_every_membership_ever_held_is_read_only_when_the_page_shows_the_ended_ones_or_a_later_page_of_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [self::membership('MemberMe')], ...self::included([])]));
        $this->api->respond('GET', self::PERSON.'/memberships', 200, self::page([self::membership('Memb0002', ['endsOn' => self::on('-30 days'), 'status' => 'ended'])], 'moreMemberships'));
        $this->api->respond('GET', self::PERSON.'/memberships', 200, self::page([self::membership('Memb0003')]));

        $now = $this->get(self::PAGE)->assertOk();
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/memberships'), 'The memberships not ended come with the record.');
        $all = $this->get(self::PAGE.'?memberships=all')->assertOk();
        $this->get(self::PAGE.'?membershipsCursor=moreMemberships&memberships=all')->assertOk();

        $now->assertSee('href="http://localhost/admin/people/'.self::OTHER.'?memberships=all" data-mh-target="'.ShowPerson::PAGED.'" data-testid="endedMemberships">Show ended memberships</a>', false);
        $all->assertDontSee('data-testid="endedMemberships"', false)->assertSee('membershipsCursor=moreMemberships', false)->assertSee('memberships=all', false);
        $this->assertSame([['returnTotalSize' => 'true'], ['cursor' => 'moreMemberships', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PERSON.'/memberships'), 'query'));
    }

    public function test_a_membership_another_person_pays_says_who_and_no_current_membership_says_so(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => [self::membership('MemberMe', ['householdId' => 'HouseHou', 'person' => ['id' => self::THIRD, 'etag' => '"r15985c63e1c6cbf672432b38b80ef4cb"', 'name' => 'The Payer']])]]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => []]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="paidBy">Paid by The Payer</span>', false);
        $this->get(self::PAGE)->assertOk()->assertSee('No current membership.');
    }

    public function test_an_email_address_not_confirmed_says_so_and_its_link_is_sent_again_with_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['emailConfirmed' => false]));
        $this->api->respond('POST', self::PERSON.'/sendEmailConfirmationLink', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->respond('POST', self::PERSON.'/sendEmailConfirmationLink', 202);

        $page = $this->get(self::PAGE)->assertOk();
        $this->assertSame(1, preg_match('/data-testid="emailLink">.*?name="idempotencyKey" value="([0-9a-f]{32})"/s', (string) $page->getContent(), $found));
        $key = $found[1] ?? '';
        $this->post(self::PAGE.'/email-confirmation-links', ['idempotencyKey' => $key])->assertRedirect('http://localhost'.self::PAGE);
        $again = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/email-confirmation-links', ['idempotencyKey' => $key])
            ->assertSessionHas('admin.done', 'Confirmation link sent');

        $page->assertSeeInOrder(['data-testid="more"', 'data-testid="emailLink"', 'Resend confirmation email', 'data-testid="sectionDetails"', 'data-testid="emailNotConfirmed"'], false);
        $page->assertDontSee('messages to it leave out anything a person typed');
        $again->assertSee('The system cannot answer just now.')->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $calls = $this->api->callsTo('POST', self::PERSON.'/sendEmailConfirmationLink');
        $this->assertSame([$key, $key], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $calls), 'The press after an unsure answer repeats the first sending.');
    }

    public function test_resend_confirmation_email_is_drawn_disabled_with_why_where_the_address_is_confirmed_or_there_is_none(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['emailConfirmed' => true]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['email' => null]));

        $confirmed = $this->get(self::PAGE)->assertOk()->assertSee('data-testid="emailConfirmed"', false);
        $none = $this->get(self::PAGE)->assertOk();

        $confirmed->assertSee('Their email address is confirmed.')->assertDontSee('/email-confirmation-links', false)->assertSee('data-testid="emailLink"', false);
        $none->assertSee('They have no email address.')->assertDontSee('/email-confirmation-links', false)->assertSee('data-testid="emailLink"', false);
    }

    public function test_the_link_is_drawn_disabled_for_a_caller_who_may_not_change_the_details(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['emailConfirmed' => false]));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk()->assertSee('data-testid="emailNotConfirmed"', false), 'emailLink');
    }

    public function test_a_second_factor_reset_refused_after_its_reauthentication_is_shown_on_the_persons_page_in_the_apis_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersSecondFactorReset);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => true]));
        $reset = self::PERSON.'/secondFactors/reset';
        $this->api->respond('POST', $reset, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 201, ['id' => 'ZqZqZq01', 'etag' => '"rb07370d4ea02adb150208184f83638a5"', 'action' => 'Reset a second factor.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/ZqZqZq01/answers', 204);
        $this->api->respond('POST', $reset, 409, self::refusal('noSecondFactor', 'This person has no second factor to reset.'));
        $action = '/admin/sign-in-sessions/second-factor-resets/'.self::OTHER;

        $this->from(self::PAGE)->post($action)->assertStatus(303);
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');
        $this->from(self::PAGE)->post($action, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])->assertStatus(303);
        $page = $this->get(self::PAGE)->assertOk();

        $this->assertCount(2, $this->api->callsTo('POST', $reset));
        $page->assertSee('data-code="noSecondFactor"', false)->assertSee('This person has no second factor to reset.');
    }

    public function test_the_cards_show_their_times_in_the_organizations_time_zone(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $person = self::person(self::OTHER);
        $this->api->respond('GET', self::PERSON, 200, $person);

        $page = $this->get(self::PAGE)->assertOk();

        $at = new \DateTimeImmutable((string) $person['createdAt']);
        $page->assertSee($at->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i T'));
        $page->assertDontSee($at->setTimezone(new \DateTimeZone('UTC'))->format('j M Y, H:i').' UTC');
    }

    public function test_a_done_sentence_flashed_for_the_page_is_drawn_once_on_the_tab_it_goes_to(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->withSession([AdminFeedback::DONE => 'The chat account was linked.'])->get(self::PAGE)->assertOk()->assertSee('data-testid="done">The chat account was linked.</div>', false);
    }

    /**
     * What a person's read carries beside the record for an admin who may be given every include.
     *
     * @param  array<string, mixed>  $given  Each include given, by name.
     * @return array<string, mixed>
     */
    private static function included(array $given): array
    {
        return ['included' => $given === [] ? new \stdClass : $given, 'includable' => ['messages', 'agreements'], 'includeWaiting' => []];
    }

    public function test_resend_confirmation_email_acts_in_place_redrawing_the_head_that_holds_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['emailConfirmed' => false]));
        $this->api->respond('POST', self::PERSON.'/sendEmailConfirmationLink', 202);

        $this->call('POST', self::PAGE.'/email-confirmation-links', ['idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed(ShowPerson::EMAIL, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::EMAIL))->assertOk()->getContent();
        $head = InPlace::part($html, 'personHead');

        $this->assertStringContainsString('data-mh-target="'.ShowPerson::EMAIL.'" data-testid="emailLink"', $head);
        $this->assertStringNotContainsString(ShowPerson::FORM_PART, ShowPerson::EMAIL, 'It sends and changes nothing of the person, so it leaves the form as typed.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Confirmation link sent', $html);
    }

    public function test_import_now_acts_in_place_redrawing_the_import_card_with_its_run_and_a_refusal_in_the_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersImportRefreshCreate, PermissionKey::MembersImportRefreshView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'importedAt' => self::at('-2 hours')]));
        $this->api->respond('POST', self::PERSON.'/importRefreshes', 202, self::importRun());
        $this->api->respond('GET', self::PERSON.'/importRefreshes/RunRunRu', 200, self::importRun());
        $this->api->respond('POST', self::PERSON.'/importRefreshes', 409, self::refusal('runInProgress', 'A run of this source is already under way.'));

        $this->call('POST', self::PAGE.'/import-refresh', [], [], [], InPlace::pressed(ShowPerson::IMPORT, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE.'?refreshRun=RunRunRu');
        $html = (string) $this->get(self::PAGE.'?refreshRun=RunRunRu', InPlace::read(ShowPerson::IMPORT))->assertOk()->getContent();
        $import = InPlace::part($html, ShowPerson::IMPORT);
        $this->call('POST', self::PAGE.'/import-refresh', [], [], [], InPlace::pressed(ShowPerson::IMPORT, 'http://localhost'.self::PAGE))->assertRedirect('http://localhost'.self::PAGE);
        $refused = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPerson::IMPORT))->assertOk()->getContent(), ShowPerson::IMPORT);

        $this->assertStringContainsString('Waiting to start.', $import);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Import started', $html);
        $this->assertStringContainsString('A run of this source is already under way.', $refused);
    }

    public function test_a_sign_in_address_saved_from_the_modal_redraws_the_sign_in_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonChangeSignInAddress);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/changeSignInAddress', 202);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personSignIn');
        $this->call('POST', self::PAGE.'/sign-in-address', ['newAddress' => 'given@example.org', 'idTypeSeen' => 'Passport', 'idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::SIGN_IN))->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-target="'.ShowPerson::SIGN_IN.'" data-testid="changeSignIn"', $card);
        $this->assertStringContainsString('data-testid="signsInWith">None</dd>', InPlace::part($html, 'personSignIn'), 'The sign-in email changes only once the person confirms it.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Confirmation sent', $html);
    }

    public function test_unlink_moves_the_persons_tag_so_it_redraws_the_form_with_the_new_tag(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonEdit, PermissionKey::MessagesChatAccountEdit, PermissionKey::MessagesChatAccountDelete, PermissionKey::MessagesChatTransportView);
        $moved = '"r77777777777777777777777777777777"';
        $this->api->respond('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 204);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['etag' => $moved]));

        $this->call('POST', self::PAGE.'/chat-accounts/'.self::TRANSPORT.'/removal', [], [], [], InPlace::pressed(PersonMessagesReader::CHANNELS, 'http://localhost'.self::PAGE))->assertNoContent();
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(PersonMessagesReader::CHANNELS))->assertOk()->getContent(), PersonMessagesReader::CHANNELS);

        $this->assertStringContainsString(ShowPerson::FORM_PART, PersonMessagesReader::CHANNELS, 'Link and Unlink name the part that holds the form.');
        $this->assertStringContainsString('name="etag" value="'.htmlspecialchars($moved, ENT_QUOTES).'"', $parts['personDetails'], 'The form carries the tag the person now has, so the next Save is not refused.');
    }

    public function test_a_chat_account_linked_from_the_modal_and_unlinked_redraws_the_channels_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MessagesChatAccountEdit, PermissionKey::MessagesChatAccountDelete, PermissionKey::MessagesChatTransportView);
        $this->api->respond('PUT', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));
        $this->api->respond('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT, 204);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->call('POST', self::PAGE.'/chat-accounts', ['pluginId' => self::TRANSPORT, 'account' => 'U0SAMPLE01', 'etag' => self::PERSON_TAG], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::MESSAGES);
        $linked = (string) $this->get(self::PAGE, InPlace::read(PersonMessagesReader::CHANNELS))->assertOk()->getContent();
        $channels = InPlace::part($linked, 'personChannels');
        $this->call('POST', self::PAGE.'/chat-accounts/'.self::TRANSPORT.'/removal', [], [], [], InPlace::pressed(PersonMessagesReader::CHANNELS, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::MESSAGES);
        $unlinked = (string) $this->get(self::PAGE, InPlace::read(PersonMessagesReader::CHANNELS))->assertOk()->getContent();

        $this->assertStringContainsString('Sample chat: U0SAMPLE01', $channels);
        $this->assertStringContainsString('data-mh-target="'.PersonMessagesReader::CHANNELS.'"', $channels, 'Unlink names the card.');
        $this->assertStringNotContainsString('data-testid="done"', $linked);
        $this->assertStringNotContainsString('U0SAMPLE01', InPlace::part($unlinked, 'personChannels'));
        $this->assertStringNotContainsString('data-testid="done"', $unlinked);
        $this->assertCount(1, $this->api->callsTo('DELETE', self::PERSON.'/chatAccounts/'.self::TRANSPORT), 'Unlinked once.');
    }

    public function test_the_channels_redrawn_for_an_admin_who_may_not_link_chat_accounts_draw_unlink_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['contactPoints' => [self::chatPoint()]]));

        $html = (string) $this->get(self::PAGE, InPlace::read(PersonMessagesReader::CHANNELS))->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'personChannels'), 'untieChat');
    }

    /**
     * A chat account linked by hand, as the API answers it among the contact points.
     *
     * @return array<string, mixed>
     */
    private static function chatPoint(): array
    {
        return ['channel' => 'chatDirectMessage', 'plugin' => ['id' => self::TRANSPORT, 'etag' => '"r591b748cf3e7f61cc533f54a6f3876bb"', 'name' => 'Sample chat'], 'address' => 'U0SAMPLE01', 'working' => true, 'suppressionReason' => null, 'linkedBy' => 'hand'];
    }

    /**
     * A chat service as listChatTransports answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  bool  $takesTies  Whether it takes a new link now.
     * @return array<string, mixed>
     */
    private static function chatTransport(string $id, string $name, bool $takesTies): array
    {
        return ['etag' => '"r8583f71f709addd882b01a24673a9768"', 'pluginId' => $id, 'name' => $name, 'state' => $takesTies ? 'inUse' : 'off', 'takesTies' => $takesTies, 'findsAccounts' => true];
    }

    /**
     * A run that brings the person up to date, as the API answers it when taken.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function importRun(array $fields = []): array
    {
        return IncludedPages::fold([
            'id' => 'RunRunRu',
            'etag' => '"r5c90314c01bfe8ba9260541e39f08097"', 'pluginId' => 'SourceSo', 'dryRun' => false, 'personId' => self::OTHER, 'state' => 'waiting',
            'startedByPersonId' => self::ME, 'startedAt' => null, 'finishedAt' => null, 'comparison' => [], 'unplacedCount' => 0, 'possibleDuplicateCount' => 0,
            'failure' => null, 'madeCount' => 0, 'changedCount' => 0, 'unchangedCount' => 0, 'refusedCount' => 0, 'settledCount' => 0, 'type' => 'full', 'changedSince' => null,
            ...$fields,
        ], ['comparison']);
    }
}
