<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\RespondToModal;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A person's agreements on their page, and an agreement signed on paper recorded there with its scan
 * (docs/design.md AGR-2, AGR-3, AGR-7, AGR-8): the card lists each agreement with its status and each
 * signature with its version, day and place, and a paper one's scan to download; the form records the
 * paper with the idempotency key its page drew and then attaches the scan's bytes; a scan refused after
 * the paper was recorded is said on the person's page, which offers to attach it; nothing changes or
 * removes a signature. Each action is offered only to a person the API says may use it, and each
 * refusal is shown in the API's words.
 */
final class PersonAgreementsTest extends AdminTestCase
{
    /** The version tag of a signature as {@see signature()} gives it. */
    private const string SIGNATURE_TAG = '"rc1e67c89a8a2066d39d4819883bf6c84"';

    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string FORM = self::PAGE.'/paperSignatures/new';

    private const string SCANNED = 'ScannedScannedScanne01';

    private const string UNSCANNED = 'UnscannedUnscannedUn01';

    private const string ONLINE = 'OnlineOnlineOnlineOn01';

    private const string GUARDIAN = 'GuardianGuardianGuar01';

    /** A PDF's first bytes, and some more. */
    private const string PDF = "%PDF-1.7\nscan";

    public function test_the_card_lists_each_agreement_and_signature_with_a_scan_to_download_and_one_to_attach(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([
            self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [
                self::signature(self::SCANNED, 'paper', 2, true, self::at('-3 days')),
                self::signature(self::ONLINE, 'portal', 1, false, self::at('-400 days')),
            ]),
            self::line('toolRulesxxxxxxxxxxxxx', 'Tool rules', false, [self::signature(self::UNSCANNED, 'paper', 1, false, self::at('-20 days'))]),
            self::line('photoRelease', 'Photo release', false, []),
        ])));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame(['include' => 'agreements,identityChecks,affiliations,messages,recurringItems,certificationHoldings,accessCards,badgeEnrollments,registrations,noShows'], $this->api->callsTo('GET', self::PERSON)[0]['query'], 'The agreements are read with the person, in the one call.');
        $page->assertSeeInOrder(['Agreements', 'Record a paper signature', 'Agreement', 'Status', 'Version', 'Signed', 'Where', 'Scan',
            'Liability waiver', 'Current', '2', self::shownDay('-3 days'), 'Paper', 'Download',
            'Portal',
            'Tool rules', 'Not current', 'Paper', 'Attach the scan',
            'Photo release', 'Not signed']);
        $page->assertSee('href="http://localhost'.self::PAGE.'/paperSignatures/new" data-testid="recordPaper"', false);
        $page->assertSee('href="http://localhost'.self::PAGE.'/agreementSignatures/'.self::SCANNED.'/scan" data-testid="downloadScan"', false);
        $page->assertSee('href="http://localhost'.self::PAGE.'/agreementSignatures/'.self::UNSCANNED.'/scan/new" data-mh-modal', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="downloadScan"'));
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="attachScan"'), 'Only a paper signature without a scan is offered one.');
        foreach (['Remove', 'Delete', 'Edit the signature'] as $absent) {
            $this->assertStringNotContainsString('>'.$absent.'<', (string) $page->getContent(), 'A signature is never changed or removed.');
        }
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_an_agreement_no_longer_asked_of_the_person_reads_the_day_it_was_signed_in_place_of_its_status(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([
            ['etag' => '"ra17f2d29184f6999719db25042eb945e"', ...self::line('toolRulesxxxxxxxxxxxxx', 'Tool rules', false, [self::signature(self::ONLINE, 'portal', 1, false, self::at('-20 days'))]), 'asked' => false, 'stillToSign' => []],
        ])));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['Tool rules', 'Signed on '.self::shownDay('-20 days'), 'Portal']);
        $this->assertStringNotContainsString('Not current', (string) $page->getContent());
        $this->assertStringNotContainsString('Not signed', (string) $page->getContent());
    }

    public function test_an_agreement_no_longer_asked_whose_only_signature_was_voided_reads_signed_with_no_day(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([
            ['etag' => '"r1af09cad89d6e309e2f6eec520bda7fc"', ...self::line('toolRulesxxxxxxxxxxxxx', 'Tool rules', false, [[...self::signature(self::ONLINE, 'portal', 1, false, self::at('-20 days')), 'voided' => true, 'counts' => false]]), 'asked' => false, 'stillToSign' => []],
        ])));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="notAsked"[^>]*>\s*Signed\s*<#', $html);
        $this->assertStringNotContainsString('Signed on', $html);
    }

    public function test_a_tablet_signature_says_the_credential_shown_and_links_who_pointed_the_tablet_where_the_read_gives_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $pointer = A::id('pointer');
        $tablet = static fn (string $id, ?string $credential, ?string $pointedBy, string $at): array => [...self::signature($id, 'checkInTablet', 2, false, $at), 'credentialType' => $credential,
            'pointedBy' => $pointedBy === null ? null : ['id' => $pointedBy, 'etag' => '"r2a8ad0b600b48e583f452cd08b93d281"', 'name' => 'Pointing Instructor']];
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([
            self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [
                $tablet(A::id('badge'), 'badge', $pointer, self::at('-1 day')),
                $tablet(A::id('pass'), 'sessionPass', null, self::at('-2 days')),
                $tablet(A::id('none'), null, $pointer, self::at('-3 days')),
                self::signature(A::id('phone'), 'checkIn', 1, false, self::at('-4 days')),
            ]),
        ])));

        $page = $this->get(self::PAGE)->assertOk();

        $html = (string) $page->getContent();
        $link = ', pointed by <a href="http://localhost/admin/people/'.$pointer.'" data-testid="tabletPointedBy">Pointing Instructor</a>';
        $this->assertStringContainsString('data-testid="signaturePlace" data-label="Where">Check-in tablet, badge shown'.$link.'</td>', $html);
        $this->assertStringContainsString('data-testid="signaturePlace" data-label="Where">Check-in tablet, session pass shown</td>', $html, 'Nobody is named where the read gives nobody.');
        $this->assertStringContainsString('data-testid="signaturePlace" data-label="Where">Check-in tablet, no credential shown'.$link.'</td>', $html);
        $this->assertStringContainsString('data-testid="signaturePlace" data-label="Where">Check in</td>', $html, 'A signature made anywhere else reads as before.');
        $this->assertSame(2, substr_count($html, 'data-testid="tabletPointedBy"'));
        $this->assertStringNotContainsString('an admin', $html);
    }

    public function test_the_cards_reads_do_not_grow_with_its_tablet_signatures(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $tablet = static fn (int $n): array => [...self::signature(A::id('tablet'.$n), 'checkInTablet', 2, false, self::at('-'.$n.' days')), 'credentialType' => 'badge', 'pointedBy' => ['id' => A::id('pointer'.$n), 'etag' => '"r5600df4e6aaf4f39845a8773a685f947"', 'name' => 'Pointing Instructor '.$n]];
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [$tablet(1)])])));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [$tablet(1)])])));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [$tablet(1), $tablet(2), $tablet(3)])])));

        $this->get(self::PAGE)->assertOk();
        $warm = count($this->api->callsBesideTheOrganization());
        $this->get(self::PAGE)->assertOk();
        $one = count($this->api->callsBesideTheOrganization()) - $warm;
        $this->get(self::PAGE)->assertOk()->assertSee('Check-in tablet, badge shown')->assertSee('Pointing Instructor 3');

        $this->assertSame($one, count($this->api->callsBesideTheOrganization()) - $warm - $one, 'Three signatures, each pointed by another person, take the reads one does.');
    }

    public function test_the_card_says_who_has_signed_each_part_of_a_minors_agreement(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $guardians = static fn (string $id): array => [...self::signature($id, 'portal', 2, false, self::at('-2 days')), 'guardianPersonId' => self::GUARDIAN, 'signer' => 'guardian', 'nameAsSigned' => 'Jane Sample'];
        $own = static fn (string $id): array => self::signature($id, 'portal', 2, false, self::at('-1 day'));
        $minors = static fn (array $line): array => [...$line, 'signers' => ['person', 'guardian']];
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sample Child', ...self::agreementsIncluded([
            $minors(self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [$own(A::id('own1')), $guardians(A::id('guardian1'))])),
            $minors([...self::line('toolRulesxxxxxxxxxxxxx', 'Tool rules', false, [$guardians(A::id('guardian2'))]), 'stillToSign' => ['person']]),
            $minors([...self::line('photoRelease', 'Photo release', false, [$own(A::id('own3'))]), 'stillToSign' => ['guardian']]),
            self::line('houseRules', 'House rules', false, []),
        ])]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['Liability waiver', 'Signed by Sample Child and by a parent or guardian, Jane Sample.',
            'Tool rules', 'Signed by a parent or guardian, Jane Sample. Sample Child has not signed.',
            'Photo release', 'Signed by Sample Child. A parent or guardian has not signed.']);
        $this->assertSame(3, substr_count((string) $page->getContent(), 'data-testid="minorSignedBy"'), 'An adult\'s agreement, House rules here, says no such sentence.');
    }

    public function test_the_card_names_the_guardian_from_the_signature_that_counts_where_a_newer_one_does_not(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $guardian = static fn (string $id, string $name, bool $counts, string $at): array => [...self::signature($id, 'portal', 2, false, $at), 'guardianPersonId' => self::GUARDIAN,
            'signer' => 'guardian', 'nameAsSigned' => $name, 'counts' => $counts];
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sample Child', ...self::agreementsIncluded([
            ['etag' => '"r34a8401f1c9fcd06321241c1f6430084"', ...self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, [$guardian(A::id('newer'), 'Newer Guardian', false, self::at('-1 day')), $guardian(A::id('older'), 'Jane Sample', true, self::at('-2 days'))]),
                'stillToSign' => ['person'], 'signers' => ['person', 'guardian']],
        ])]));

        $this->get(self::PAGE)->assertOk()->assertSee('Signed by a parent or guardian, Jane Sample. Sample Child has not signed.')->assertDontSee('Newer Guardian.');
    }

    public function test_a_person_who_has_turned_18_is_drawn_as_an_adult_because_the_agreement_takes_their_part_alone(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $old = [...self::signature(A::id('old'), 'portal', 2, false, self::at('-400 days')), 'guardianPersonId' => self::GUARDIAN, 'signer' => 'guardian', 'nameAsSigned' => 'Jane Sample', 'counts' => false];
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sample Adult', ...self::agreementsIncluded([
            self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, [$old]),
        ])]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('Liability waiver')->assertDontSee('data-testid="minorSignedBy"', false)->assertDontSee('a parent or guardian');
    }

    public function test_an_admin_who_may_only_read_agreements_is_offered_no_paper_and_one_who_may_not_is_shown_no_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([
            self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [self::signature(self::UNSCANNED, 'paper', 1, false, self::at('-3 days'))]),
        ])));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));

        $reader = $this->get(self::PAGE)->assertOk();
        $none = $this->get(self::PAGE)->assertOk();

        $reader->assertSee('data-testid="agreements"', false)->assertSee('Liability waiver');
        self::assertControlDisabled($reader, 'recordPaper');
        self::assertControlDisabled($reader, 'attachScan');
        $none->assertDontSee('data-testid="agreements"', false)->assertDontSee('Record a paper signature');
    }

    public function test_agreements_that_wait_for_a_reauthentication_say_so_in_their_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => ['agreements'], 'includeWaiting' => ['agreements']]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="agreementsNotShown"', false)->assertSee('Confirm it is you to see this.');
    }

    public function test_the_form_offers_the_agreements_the_guardians_and_a_file_and_carries_an_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sample Child', 'guardians' => [['id' => self::GUARDIAN, 'etag' => '"r78a134a030ce08c14522a48f573bf796"', 'name' => 'Sample Guardian', 'email' => null, 'phone' => null]],
            ...self::agreementsIncluded([['etag' => '"r7dd1d04ff8fca677e8f81de3634318a9"', ...self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, []), 'stillToSign' => ['person', 'guardian'], 'signers' => ['person', 'guardian']]])]));
        $this->api->respond('GET', '/api/v1/documents', 200, self::page([self::agreement('liabilityWaiverxxxxxxx', 'Liability waiver', 3), self::agreement('toolRulesxxxxxxxxxxxxx', 'Tool rules', 1)]));

        $form = $this->get(self::FORM)->assertOk();

        $this->assertSame(['signing' => 'true', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/documents')[0]['query']);
        $this->assertSame(['include' => 'agreements'], $this->api->callsTo('GET', self::PERSON)[0]['query'], 'The form reads the person with their agreements, for the parts they take.');
        $form->assertSee('enctype="multipart/form-data"', false)->assertSee('data-testid="paperSignatureForm"', false);
        $this->assertSame('Record', self::recordButton($form), 'The act\'s own verb stands where Save stands.');
        $form->assertSeeInOrder(['Record a paper signature', 'For Sample Child.', 'Agreement', 'Choose an agreement', 'Liability waiver', 'Tool rules',
            'Version', 'Current versions: Liability waiver 3, Tool rules 1.', 'Date signed', "The member's signature", 'Name as signed', "A parent or guardian's signature", 'Not on record', 'Sample Guardian', 'Name as signed', 'Scan'], false);
        $form->assertSee('name="scan"', false)->assertSee('accept="application/pdf,image/jpeg,image/png"', false);
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $form->getContent()));
        self::assertEveryFormCarriesTheToken($form);
    }

    public function test_one_agreement_is_chosen_with_its_current_version_and_a_person_without_a_guardian_is_not_asked_who_signed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', '/api/v1/documents', 200, self::page([self::agreement('liabilityWaiverxxxxxxx', 'Liability waiver', 3)]));

        $form = $this->get(self::FORM)->assertOk();

        $form->assertDontSee('Choose an agreement')->assertDontSee("A parent or guardian's signature", false)->assertSee('name="versionNumber"', false)->assertSee('value="3"', false);
        $this->assertMatchesRegularExpression('#<option value="liabilityWaiverxxxxxxx"\s*selected#', (string) $form->getContent());
    }

    public function test_for_a_caller_not_shown_ages_the_form_draws_its_parts_from_the_agreements_signers(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $unshown = static fn (array $signers): array => array_diff_key(self::person(self::OTHER, ['displayName' => 'Sample Child', 'dateOfBirth' => null,
            ...self::agreementsIncluded([[...self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, []), 'stillToSign' => $signers, 'signers' => $signers]])]), ['under18' => true]);
        $this->api->respond('GET', self::PERSON, 200, $unshown(['person', 'guardian']));
        $this->api->respond('GET', self::PERSON, 200, $unshown(['person']));
        $this->api->always('GET', '/api/v1/documents', 200, self::page([self::agreement('liabilityWaiverxxxxxxx', 'Liability waiver', 3)]));

        $two = $this->get(self::FORM)->assertOk();
        $one = $this->get(self::FORM)->assertOk();

        $two->assertSeeInOrder(["The member's signature", "A parent or guardian's signature", 'name="scan"'], false);
        $one->assertSee('Name as signed')->assertSee('name="scan"', false)->assertDontSee("A parent or guardian's signature", false);
    }

    public function test_the_form_is_an_acts_page_with_back_alone_to_the_person_keeping_the_list_they_were_opened_from(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $from = '?'.http_build_query(['from' => '/admin/people?status=good']);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['displayName' => 'Sample Signer', ...self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, [])])]));
        $this->api->always('GET', self::PERSON.'/neighbors', 200, ['etag' => '"rfbbbf2ea2a259c9ad27270c6c3d15d56"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->respond('GET', '/api/v1/documents', 200, self::page([self::agreement('liabilityWaiverxxxxxxx', 'Liability waiver', 3)]));
        $this->api->respond('POST', self::PERSON.'/paperSignatures', 201, ['items' => [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))]]);
        $this->api->respond('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan', 200, self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day')));

        $person = $this->get(self::PAGE.$from)->assertOk();
        $page = $this->get(self::FORM.$from)->assertOk();
        $this->post(self::PAGE.'/paperSignatures'.$from, [...self::typed(), 'scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)])
            ->assertRedirect('http://localhost'.self::PAGE.$from);

        $card = HTMLDocument::createFromString((string) $person->getContent(), LIBXML_NOERROR)->querySelector('a[data-testid="recordPaper"]');
        $this->assertSame('http://localhost'.self::FORM.$from, $card?->getAttribute('href'), 'The card leads to the page, carrying the list.');
        $this->assertFalse($card->hasAttribute('data-mh-modal'));
        $html = (string) $page->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'It is no modal.');
        $head = $document->querySelector('[data-testid="recordHead"]');
        $this->assertNotNull($head);
        $this->assertSame('Record a paper signature', trim((string) $head->querySelector('h1')?->textContent));
        $back = $head->querySelector('[data-testid="back"]');
        $this->assertSame('http://localhost'.self::PAGE.$from, $back?->getAttribute('href'));
        $this->assertSame('Back to Sample Signer', $back->getAttribute('title'));
        $record = $head->querySelector('[data-testid="save"]');
        $this->assertSame('paperSignatureForm', $record?->getAttribute('form'));
        $this->assertFalse($record->hasAttribute('disabled'), 'Record can be pressed from the start.');
        foreach (['more', 'discard', 'previous'] as $absent) {
            $this->assertNull($head->querySelector('[data-testid="'.$absent.'"]'), 'No '.$absent.'.');
        }
        $form = $document->getElementById('paperSignatureForm');
        $this->assertSame('http://localhost'.self::PAGE.'/paperSignatures'.$from, $form?->getAttribute('action'));
        $this->assertTrue($form->hasAttribute('data-mh-page'), 'Its answer is another address, so it is sent as a page.');
        $this->assertNull($form->querySelector('form'), 'No form inside its form.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_the_forms_fields_and_record_are_drawn_disabled_for_a_person_who_may_not_record_one(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', '/api/v1/documents', 200, self::page([self::agreement('liabilityWaiverxxxxxxx', 'Liability waiver', 3)]));

        $page = $this->get(self::FORM)->assertOk();

        self::assertControlDisabled($page, 'save');
        $this->assertSame('Record', self::recordButton($page));
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $this->assertTrue($document->querySelector('#paperSignatureForm fieldset.mh-record__fields')?->hasAttribute('disabled'), 'Its fields are drawn disabled, never left out.');
        foreach (['documentId', 'versionNumber', 'signedOn', 'nameAsSigned', 'scan'] as $field) {
            $this->assertNotNull($document->querySelector('#paperSignatureForm [name="'.$field.'"]'), $field.' is drawn.');
        }
        $page->assertSee('data-testid="paperSignatureNoPermission"', false)->assertSee(NoPermission::WORDS);
    }

    public function test_recording_sends_the_paper_with_the_forms_key_then_the_scans_bytes_and_goes_to_the_person(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $key = str_repeat('ab', 16);
        $this->api->respond('POST', self::PERSON.'/paperSignatures', 201, ['items' => [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))]]);
        $this->api->respond('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan', 200, self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day')));

        $this->post(self::PAGE.'/paperSignatures', [...self::typed(), 'idempotencyKey' => $key, 'scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'Paper signature recorded');

        $recorded = $this->api->callsTo('POST', self::PERSON.'/paperSignatures');
        $this->assertCount(1, $recorded);
        $this->assertSame(['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 2, 'signedOn' => self::on('-1 day'), 'nameAsSigned' => 'Paper Signer'], $recorded[0]['body'], 'An adult\'s paper carries the one name.');
        $this->assertSame($key, $recorded[0]['headers']['Idempotency-Key']);
        $this->assertSame(self::PDF, $this->api->callsTo('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan')[0]['body']);
        $this->assertSame(self::SIGNATURE_TAG, $this->api->callsTo('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan')[0]['headers']['If-Match'] ?? null,
            'The scan goes with the tag the recorded signature was answered with, and nothing is read for it.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON));
    }

    public function test_a_paper_recorded_without_a_scan_is_kept_and_no_scan_is_sent(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('POST', self::PERSON.'/paperSignatures', 201, ['items' => [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))]]);

        $this->post(self::PAGE.'/paperSignatures', [...self::typed(), 'idempotencyKey' => str_repeat('ab', 16)])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'Paper signature recorded');

        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/paperSignatures'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan'), 'The scan is optional (AGR-7): none chosen, none sent.');
    }

    public function test_a_minors_paper_sends_both_parts_and_puts_the_scan_on_each_signature(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $second = A::id('guardiansSignature');
        $this->api->respond('POST', self::PERSON.'/paperSignatures', 201, ['items' => [
            self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day')),
            [...self::signature($second, 'paper', 2, false, self::at('-1 day')), 'etag' => '"rd740b9f51f35d5310e74ee33b41b6422"', 'guardianPersonId' => self::GUARDIAN, 'signer' => 'guardian'],
        ]]);
        foreach ([self::UNSCANNED, $second] as $id) {
            $this->api->respond('PUT', '/api/v1/agreementSignatures/'.$id.'/scan', 200, self::signature($id, 'paper', 2, true, self::at('-1 day')));
        }

        $this->post(self::PAGE.'/paperSignatures', [...self::typed(), 'minor' => '1', 'nameAsSigned' => 'Sample Child', 'guardianPersonId' => self::GUARDIAN, 'guardianNameAsSigned' => 'Sample Guardian',
            'scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)])->assertRedirect('http://localhost'.self::PAGE);

        $body = $this->api->callsTo('POST', self::PERSON.'/paperSignatures')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['Sample Child', 'Sample Guardian', self::GUARDIAN], [$body['nameAsSigned'] ?? null, $body['guardianNameAsSigned'] ?? null, $body['guardianPersonId'] ?? null]);
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan'));
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/agreementSignatures/'.$second.'/scan'));
        $this->assertSame('"rd740b9f51f35d5310e74ee33b41b6422"', $this->api->callsTo('PUT', '/api/v1/agreementSignatures/'.$second.'/scan')[0]['headers']['If-Match'] ?? null, 'Each scan goes with its own signature\'s tag.');
    }

    public function test_a_minors_paper_leaves_out_the_part_left_empty(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        foreach ([1, 2] as $ignored) {
            $this->api->respond('POST', self::PERSON.'/paperSignatures', 201, ['items' => [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))]]);
            $this->api->respond('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan', 200, self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day')));
        }

        $this->post(self::PAGE.'/paperSignatures', [...self::typed(), 'minor' => '1', 'nameAsSigned' => '', 'guardianPersonId' => '', 'guardianNameAsSigned' => 'Sample Guardian',
            'scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)]);
        $this->post(self::PAGE.'/paperSignatures', [...self::typed(), 'minor' => '1', 'nameAsSigned' => 'Sample Child', 'guardianPersonId' => '', 'guardianNameAsSigned' => '',
            'scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)]);

        $calls = $this->api->callsTo('POST', self::PERSON.'/paperSignatures');
        $this->assertSame(['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 2, 'signedOn' => self::on('-1 day'), 'guardianNameAsSigned' => 'Sample Guardian'], $calls[0]['body'], 'The member\'s part left empty.');
        $this->assertSame(['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 2, 'signedOn' => self::on('-1 day'), 'nameAsSigned' => 'Sample Child'], $calls[1]['body'], 'The guardian\'s part left empty.');
    }

    public function test_a_form_without_a_version_is_sent_back_and_records_nothing(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);

        $this->post(self::PAGE.'/paperSignatures', [...self::typed(), 'versionNumber' => 'two', 'scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)])
            ->assertRedirect('http://localhost'.self::FORM)->assertSessionHas('admin.refusal.fields.versionNumber', 'Give the number of the version on the paper.')
            ->assertSessionHas('_old_input.nameAsSigned', 'Paper Signer');

        $this->assertSame([], $this->api->callsTo('POST', self::PERSON.'/paperSignatures'));
    }

    public function test_a_paper_the_api_refuses_comes_back_beside_the_form_in_its_words_and_no_scan_is_sent(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('POST', self::PERSON.'/paperSignatures', 422, self::refusal('guardianNeeded', 'A person under 18 signs through a guardian on record.'));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', '/api/v1/documents', 200, self::page([self::agreement('liabilityWaiverxxxxxxx', 'Liability waiver', 3), self::agreement('toolRulesxxxxxxxxxxxxx', 'Tool rules', 1)]));

        $this->from(self::FORM)->post(self::PAGE.'/paperSignatures', [...self::typed(), 'documentId' => 'toolRulesxxxxxxxxxxxxx', 'scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)])
            ->assertRedirect('http://localhost'.self::FORM);
        $form = $this->get(self::FORM)->assertOk();

        $form->assertSee('A person under 18 signs through a guardian on record.')->assertSee('value="Paper Signer"', false);
        $this->assertMatchesRegularExpression('#<option value="toolRulesxxxxxxxxxxxxx"\s*selected#', (string) $form->getContent());
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan'));
    }

    public function test_a_scan_refused_after_the_paper_was_recorded_is_said_on_the_persons_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $this->api->respond('POST', self::PERSON.'/paperSignatures', 201, ['items' => [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))]]);
        $this->api->respond('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan', 422, self::refusal('fileRefused', 'That file is not a PDF, JPEG or PNG.'));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([
            self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))]),
        ])));

        $this->post(self::PAGE.'/paperSignatures', [...self::typed(), 'scan' => UploadedFile::fake()->createWithContent('release.gif', 'GIF89a')])
            ->assertRedirect('http://localhost'.self::PAGE)->assertSessionMissing('admin.done');
        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['data-testid="scanNotAttached"', 'The paper signature was recorded, but its scan was not attached.', 'That file is not a PDF, JPEG or PNG.', 'Attach the scan'], false);
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/paperSignatures'));
    }

    public function test_attaching_a_scan_later_sends_its_bytes_and_a_refusal_is_shown_on_its_form(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $path = '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan';
        $form = self::PAGE.'/agreementSignatures/'.self::UNSCANNED.'/scan';
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))])])));
        $this->api->respond('PUT', $path, 200, self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day')));
        $this->api->respond('PUT', $path, 409, self::refusal('scanNotTaken', 'This signature has its scan already. A scan is never replaced.'));

        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, [self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day'))])])));

        $drawn = $this->get($form.'/new')->assertOk();
        $this->put($form, ['scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF), 'etag' => self::SIGNATURE_TAG])->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'Scan added');
        $this->put($form, ['scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF), 'etag' => self::SIGNATURE_TAG])->assertRedirect('http://localhost'.$form.'/new');
        $this->get($form.'/new')->assertOk()->assertSee('This signature has its scan already. A scan is never replaced.');
        $this->put($form, [])->assertRedirect('http://localhost'.$form.'/new')->assertSessionHas('admin.refusal.fields.scan', 'Choose the scan of the paper.');

        $drawn->assertSee('enctype="multipart/form-data"', false)->assertSee('name="_method" value="PUT"', false)->assertSee('Attach it');
        $this->assertSame(self::PDF, $this->api->callsTo('PUT', $path)[0]['body']);
        $this->assertCount(2, $this->api->callsTo('PUT', $path), 'A form with no file reaches no address.');
        $drawn->assertSee('<input type="hidden" name="etag" value="'.e(self::SIGNATURE_TAG).'">', false);
        $this->assertSame(['include' => 'agreements'], $this->api->callsTo('GET', self::PERSON)[0]['query'], 'The form reads the person\'s agreements for the signature\'s tag.');
        $this->assertSame(self::SIGNATURE_TAG, $this->api->callsTo('PUT', $path)[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_scan_is_downloaded_as_an_attachment_never_kept_and_a_refusal_is_shown_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView);
        $path = '/api/v1/agreementSignatures/'.self::SCANNED.'/scan';
        $this->api->respondWithFile('GET', $path, self::PDF, 'application/pdf', 'signedAgreement.pdf');
        $this->api->respond('GET', $path, 404, self::refusal('notFound', 'There is nothing here.'));

        $file = $this->get(self::PAGE.'/agreementSignatures/'.self::SCANNED.'/scan');
        $refused = $this->get(self::PAGE.'/agreementSignatures/'.self::SCANNED.'/scan');

        $file->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'attachment; filename="signedAgreement.pdf"')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(self::PDF, $file->getContent());
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $refused->assertSee('There is nothing here.');
    }

    public function test_a_paper_signature_recorded_on_its_page_goes_to_the_person_and_a_scan_saved_from_its_modal_redraws_the_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersAgreementSignatureView, PermissionKey::MembersAgreementSignatureMineView, PermissionKey::MembersAgreementSignatureEdit, PermissionKey::MembersPaperSignatureCreate, PermissionKey::MembersSignatureRequestCreate, PermissionKey::MembersSignatureRequestView);
        $kept = self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day'));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', false, [])])));
        $this->api->respond('POST', self::PERSON.'/paperSignatures', 201, ['items' => [self::signature(self::UNSCANNED, 'paper', 2, false, self::at('-1 day'))]]);
        $this->api->respond('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan', 200, $kept);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day'))])])));
        $this->api->respond('PUT', '/api/v1/agreementSignatures/'.self::UNSCANNED.'/scan', 200, $kept);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::agreementsIncluded([self::line('liabilityWaiverxxxxxxx', 'Liability waiver', true, [self::signature(self::UNSCANNED, 'paper', 2, true, self::at('-1 day'))])])));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personAgreements');
        $this->call('POST', self::PAGE.'/paperSignatures', [...self::typed(), 'idempotencyKey' => str_repeat('ab', 16)], [], ['scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)])
            ->assertRedirect('http://localhost'.self::PAGE);
        $recorded = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->call('PUT', self::PAGE.'/agreementSignatures/'.self::UNSCANNED.'/scan', ['etag' => self::SIGNATURE_TAG], [], ['scan' => UploadedFile::fake()->createWithContent('release.pdf', self::PDF)], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $attached = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::AGREEMENTS))->assertOk()->getContent();

        $this->assertStringContainsString('/paperSignatures/new" data-testid="recordPaper"', $card, 'A plain link: the form is a page of its own.');
        $this->assertStringContainsString('data-testid="downloadScan"', InPlace::part($recorded, 'personAgreements'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Paper signature recorded</div>', $recorded);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Scan added</div>', $attached);
    }

    /**
     * The first words of the head's button that sends the form, without the kit's sentence of a disabled one.
     *
     * @param  TestResponse<Response>  $page  The form's page.
     */
    private static function recordButton(TestResponse $page): string
    {
        $button = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="recordHead"] [data-testid="save"]');

        return trim((string) $button?->firstChild?->textContent);
    }

    /**
     * What the form sends but the scan and the key.
     *
     * @return array<string, string>
     */
    private static function typed(): array
    {
        return ['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => '2', 'signedOn' => self::on('-1 day'), 'nameAsSigned' => 'Paper Signer'];
    }

    /**
     * The fields of a person's read that give the agreements as its include.
     *
     * @param  list<array<string, mixed>>  $lines  Where the person stands in each agreement.
     * @return array<string, mixed>
     */
    private static function agreementsIncluded(array $lines): array
    {
        return ['included' => ['agreements' => self::page($lines)], 'includable' => ['agreements'], 'includeWaiting' => []];
    }

    /**
     * Where the person stands in one agreement.
     *
     * @param  string  $key  The agreement's key.
     * @param  string  $name  Its title.
     * @param  bool  $current  Whether the person is current in it.
     * @param  list<array<string, mixed>>  $signatures  Their signatures of it.
     * @return array<string, mixed>
     */
    private static function line(string $key, string $name, bool $current, array $signatures): array
    {
        return ['etag' => '"r7479869119d144776b5010d31c480b36"', 'personId' => self::OTHER, 'documentId' => $key, 'title' => $name, 'currentVersionNumber' => 2, 'asked' => true, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null,
            'signatures' => array_map(static fn (array $signature): array => [...$signature, 'documentId' => $key], $signatures)];
    }

    /**
     * A signature as the API answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $place  Where it was signed.
     * @param  int  $version  The version signed.
     * @param  bool  $hasScan  Whether its scan is kept.
     * @param  string  $signedAt  When it was signed.
     * @return array<string, mixed>
     */
    private static function signature(string $id, string $place, int $version, bool $hasScan, string $signedAt): array
    {
        return ['id' => $id, 'etag' => '"rc1e67c89a8a2066d39d4819883bf6c84"', 'personId' => self::OTHER, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => $version, 'guardianPersonId' => null, 'signer' => 'person',
            'place' => $place, 'credentialType' => null, 'nameAsSigned' => 'Paper Signer', 'signedAt' => $signedAt, 'voided' => false, 'hasScan' => $hasScan, 'counts' => true, 'pointedBy' => null];
    }

    /**
     * An agreement as listDocuments answers a document that must be signed.
     *
     * @param  string  $key  Its document id.
     * @param  string  $name  Its title.
     * @param  int  $version  The number of the version people sign now.
     * @return array<string, mixed>
     */
    private static function agreement(string $key, string $name, int $version): array
    {
        return ['id' => $key, 'etag' => '"r1336f2dd7274d2a280f4b3adcdc47b8a"', 'title' => $name, 'description' => '', 'version' => $version, 'bodyFormat' => 'markdown', 'changedAt' => self::at('-30 days'), 'audience' => null, 'inMenu' => false,
            'signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false], 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]];
    }

    /**
     * A day some time from now as the card shows it, in the organization's time zone.
     *
     * @param  string  $relative  How far from now, as PHP reads it.
     */
    private static function shownDay(string $relative): string
    {
        return (new \DateTimeImmutable(self::at($relative)))->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y');
    }
}
