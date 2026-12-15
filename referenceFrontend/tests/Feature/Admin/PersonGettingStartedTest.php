<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Support\Admin\PersonSections;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\PricingLevelAnswers;
use Tests\Support\ProgramAnswers;
use Tests\Support\RequirementAnswers as R;

/**
 * The Getting started card that leads the Overview of a person's page (docs/design.md ADM-2): a line for
 * the membership, the agreements, a sign-in and the orientation, in that order, each saying how it stands with
 * the button of the card that does it, drawn while one is still to do and gone once all are done. A line
 * whose read the caller may not make is left out.
 */
final class PersonGettingStartedTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    public function test_a_person_with_nothing_yet_has_the_four_lines_in_order_each_with_its_cards_button(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->scriptPerson([], [self::agreement('membership', 'Member agreement', false), self::agreement('rules', 'House rules', false)], null, [], []);

        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();
        $card = self::card($html);

        $page->assertSeeInOrder(['data-testid="sectionOverview"', 'data-testid="gettingStarted"', 'data-testid="memberships"'], false);
        $this->assertSame([
            'gettingStartedMembership' => 'Membership None yet',
            'gettingStartedAgreements' => 'Agreements 2 not signed',
            'gettingStartedSignIn' => 'Sign-in None',
            'gettingStartedOrientation' => 'Orientation Not registered. Last: it sets up their access.',
        ], self::lines($card));
        $this->assertSame(4, substr_count($card, 'class="mh-onboarding__mark"'), 'Each line still to do has the empty mark.');
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach (['assignMembership' => 'gettingStartedAssignMembership', 'recordPaper' => 'gettingStartedRecordPaper', 'changeSignIn' => 'gettingStartedChangeSignIn'] as $cards => $own) {
            $this->assertSame($document->querySelector('[data-testid="'.$cards.'"]')?->getAttribute('href'), $document->querySelector('[data-testid="'.$own.'"]')?->getAttribute('href'), $own.' leads where the card\'s own button does.');
        }
        $this->assertStringContainsString('data-mh-modal data-mh-page data-testid="gettingStartedAssignMembership">Assign membership</a>', $card);
        $this->assertStringContainsString('data-mh-modal data-mh-target="'.ShowPerson::SIGN_IN.'" data-testid="gettingStartedChangeSignIn">Add sign-in email</a>', $card);
        $this->assertStringContainsString('href="http://localhost/portal/onboarding/'.self::OTHER.'" data-mh-page data-testid="gettingStartedOnboarding">Open Onboarding</a>', $card);
        $this->assertStringContainsString('personGettingStarted', ShowPerson::STANDING.' '.ShowPerson::AGREEMENTS.' '.ShowPerson::SIGN_IN, 'The presses that change a line redraw the card.');
    }

    public function test_a_coming_registration_for_a_class_that_grants_the_orientation_says_so(): void
    {
        $this->holding(...PermissionKey::cases());
        $startsAt = self::at('+3 days');
        $this->scriptPerson([], [], null, [], [self::registration($startsAt)]);
        $this->api->respond('GET', '/api/v1/programs/'.A::id('orientationProgram'), 200, ProgramAnswers::program('orientationProgram', ['name' => 'New member orientation', 'grantedCertifications' => [R::summary()]]));

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $moment = (new \DateTimeImmutable($startsAt))->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y');
        $this->assertSame('Orientation Registered for Orientation night on '.$moment.'. Last: it sets up their access.', self::lines($card)['gettingStartedOrientation']);
        $this->assertSame('Agreements All signed', self::lines($card)['gettingStartedAgreements']);
        $this->assertStringContainsString('class="mh-onboarding__mark mh-onboarding__mark--done"', $card, 'A line done has the filled mark.');
    }

    public function test_a_person_who_has_everything_has_no_card(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->scriptPerson([self::membership('MembershipMembership01')], [self::agreement('membership', 'Member agreement', true)], 'signs@example.org', [self::orientationHeld()], []);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="gettingStarted"', $html);
        $this->assertStringContainsString('<div id="personGettingStarted" data-mh-part hidden></div>', $html, 'The part stands empty, so a press can draw it.');
    }

    public function test_a_line_whose_read_the_caller_may_not_make_is_left_out(): void
    {
        $this->holding(...array_values(array_filter(PermissionKey::cases(), static fn (PermissionKey $key): bool => $key !== PermissionKey::MembersPersonListView)));
        $this->scriptPerson([], [], null, [], []);

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent());

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/requirements'), 'What entering requires is not read.');
        $this->assertArrayNotHasKey('gettingStartedOrientation', self::lines($card));
        $this->assertArrayHasKey('gettingStartedMembership', self::lines($card));
    }

    /**
     * Script the person's read, with what the card reads.
     *
     * @param  list<array<string, mixed>>  $memberships  Their current memberships.
     * @param  list<array<string, mixed>>  $agreements  Where they stand in each agreement.
     * @param  ?string  $signInAddress  The address they sign in with; null for none.
     * @param  list<array<string, mixed>>  $holdings  Their certifications.
     * @param  list<array<string, mixed>>  $registrations  Their registrations.
     */
    private function scriptPerson(array $memberships, array $agreements, ?string $signInAddress, array $holdings, array $registrations): void
    {
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'memberships' => $memberships, 'signInAddress' => $signInAddress, 'secondFactorSetUp' => false, 'roles' => [],
            'included' => ['agreements' => self::page($agreements), 'certificationHoldings' => self::page($holdings), 'registrations' => self::page($registrations)],
            'includable' => ['agreements', 'certificationHoldings', 'registrations'], 'includeWaiting' => [],
        ]));
        $this->api->respond('GET', self::PERSON.'/requirements', 200, R::list(self::OTHER, [], [R::summary()]));
        $this->answerOtherSections(self::OTHER);
    }

    /**
     * The Getting started card of the page's Overview.
     *
     * @param  string  $html  The page.
     */
    private static function card(string $html): string
    {
        $overview = PersonPageAnswers::section($html, PersonSections::OVERVIEW);
        self::assertSame(1, preg_match('#<section[^>]*data-testid="gettingStarted"[^>]*>.*?</section>#s', $overview, $card), 'The card is drawn.');

        return $card[0] ?? '';
    }

    /**
     * Each line of the card, by its test id, as its name and how it stands read.
     *
     * @param  string  $card  The card.
     * @return array<string, string>
     */
    private static function lines(string $card): array
    {
        $lines = [];
        foreach (HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR)->querySelectorAll('li.mh-onboarding__step') as $line) {
            $name = trim((string) $line->querySelector('.mh-onboarding__name')?->textContent);
            $stands = trim((string) $line->querySelector('.mh-onboarding__line')?->textContent);
            $lines[(string) $line->getAttribute('data-testid')] = $name.' '.$stands;
        }

        return $lines;
    }

    /**
     * Where the person stands in one agreement asked of them, never signed or signed and current.
     *
     * @param  string  $key  The agreement's key.
     * @param  string  $title  Its title.
     * @param  bool  $current  Whether they are current in it.
     * @return array<string, mixed>
     */
    private static function agreement(string $key, string $title, bool $current): array
    {
        return ['etag' => '"r7479869119d144776b5010d31c480b36"', 'personId' => self::OTHER, 'documentId' => A::id($key), 'title' => $title, 'currentVersionNumber' => 1, 'asked' => true, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null,
            'signatures' => $current ? [['id' => A::id($key.'Signed'), 'etag' => '"rc1e67c89a8a2066d39d4819883bf6c84"', 'personId' => self::OTHER, 'documentId' => A::id($key), 'versionNumber' => 1, 'guardianPersonId' => null, 'signer' => 'person',
                'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Person', 'signedAt' => self::at('-3 days'), 'voided' => false, 'hasScan' => false, 'counts' => true, 'pointedBy' => null]] : []];
    }

    /**
     * The orientation, held and current.
     *
     * @return array<string, mixed>
     */
    private static function orientationHeld(): array
    {
        return [
            'id' => A::id('orientationHeld'), 'etag' => '"rf65120fc8d9456baf48c4f84b0aa2b4f"', 'person' => ['id' => self::OTHER, 'etag' => '"r3e612094ce338f1d7a59f3db8b6a7924"', 'name' => 'Sample Person'], 'certification' => R::summary(),
            'state' => 'current', 'validFrom' => self::on('-1 year'), 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => [], 'area' => null, 'lastGrant' => ['id' => A::id('orientationGrant'), 'etag' => '"ra58c2c75c3f966b387303004f46817f5"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => self::at('-1 year'), 'periodStartsOn' => self::on('-1 year'), 'sourceSession' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'neededBy' => [], 'createdAt' => self::at('-1 year'), 'updatedAt' => self::at('-1 day'),
        ];
    }

    /**
     * A coming registration for a class of the orientation's program.
     *
     * @param  string  $startsAt  When the class starts.
     * @return array<string, mixed>
     */
    private static function registration(string $startsAt): array
    {
        $person = ['id' => self::OTHER, 'etag' => '"r446e9351cdf2460d16339703b0a8097b"', 'name' => 'Sample Person'];

        return [
            'id' => A::id('orientationSeat'), 'etag' => '"reb040768a7d89d727da3fc72e58c0f1e"', 'session' => ['id' => A::id('orientationNight'), 'etag' => '"rbeedc563758bc719f91a3ee1c68d2007"', 'name' => 'Orientation night'], 'sessionStartsAt' => $startsAt, 'person' => $person, 'registeredBy' => $person, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => self::at('-1 day'), 'confirmedAt' => self::at('-1 day'), 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null,
            'mayCancel' => true, 'mayCancelUntil' => $startsAt, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
            'program' => ['id' => A::id('orientationProgram'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'New member orientation'],
        ];
    }
}
