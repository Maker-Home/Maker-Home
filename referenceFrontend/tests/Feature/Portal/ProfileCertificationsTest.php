<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Profile\ShowChild;
use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Support\Admin\MembershipWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The card Certifications on the portal's profile and on a guardian's page of their child (docs/design.md
 * POR-9, CERT-7): each certification held that counts now with when it ends, those that have stopped
 * counting below them, muted, the refresher program's page where one may be renewed now, and a sentence with
 * the Classes page where none is held, every state as `listPersonCertificationHoldings` answers it; under
 * one that counts and carries permissions, what else the person loses when it expires (CERT-8).
 */
final class ProfileCertificationsTest extends PortalTestCase
{
    public function test_the_certifications_that_count_stand_first_with_when_they_end_and_those_stopped_below_muted(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings', 200, A::list([
            self::holding('laser', 'Laser engraver', 'expired', self::day('-10 days')),
            self::holding('lathe', 'Wood lathe', 'current', self::day('+200 days')),
            self::holding('orient', 'Orientation', 'current', null),
            self::holding('router', 'CNC router', 'revoked', self::day('+100 days'), revocation: ['revokedAt' => self::day('-3 days').'T12:00:00Z', 'revokedBy' => null, 'reason' => 'Left it running.']),
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::CERTIFICATIONS);

        $this->assertMatchesRegularExpression('#<section class="mh-record-section" id="certificationsSection" aria-labelledby="certificationsSectionTitle"[^>]*>\s*<div class="card mh-card">\s*<div class="card-header">\s*<h2 class="card-title" id="certificationsSectionTitle">Certifications</h2>\s*</div>\s*<div id="profileCertifications" data-mh-part#', (string) $this->get('/portal/profile')->getContent(), 'The certifications are a section of their own, one card.');
        $this->assertSame(2, substr_count($card, 'data-testid="certificationLine"'));
        $this->assertSame(2, substr_count($card, 'data-testid="certificationStopped"'));
        $this->assertSame(2, substr_count($card, 'class="list-group-item text-secondary"'), 'Those that stopped counting are muted.');
        $order = ['Wood lathe', 'Expires '.MembershipWords::day(self::day('+200 days')), 'Orientation', 'Does not expire',
            'Laser engraver', 'Expired '.MembershipWords::day(self::day('-10 days')), 'CNC router', 'Revoked '.MembershipWords::day(self::day('-3 days'))];
        $at = 0;
        foreach ($order as $words) {
            $found = strpos($card, $words, $at);
            $this->assertNotFalse($found, $words.' stands in its place.');
            $at = (int) $found;
        }
        $this->assertStringNotContainsString('Renew:', $card, 'None of these names a refresher program.');
    }

    public function test_a_certification_that_may_be_renewed_now_links_its_refresher_program(): void
    {
        $this->signInAsMember();
        $refresher = ['program' => ['id' => A::id('laserRefresh'), 'etag' => '"r3b3efd842f981b71a5f0c4a465eaa6b8"', 'name' => 'Laser refresher'], 'nextSession' => null];
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings', 200, A::list([
            self::holding('laser', 'Laser engraver', 'dueForRenewal', self::day('+20 days'), refresher: $refresher),
            self::holding('lathe', 'Wood lathe', 'current', self::day('+200 days'), refresher: $refresher),
            self::holding('mill', 'Milling machine', 'lapsed', self::day('-200 days'), refresher: $refresher),
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::CERTIFICATIONS);

        $this->assertSame(1, substr_count($card, 'data-testid="renewCertification"'), 'Only the one due for renewal is offered it.');
        $this->assertStringContainsString('<a href="/programs/'.A::id('laserRefresh').'/laser-refresher" data-testid="renewCertification">Renew: Laser refresher</a>', $card);
    }

    public function test_a_person_with_none_is_told_so_and_pointed_at_the_classes(): void
    {
        $this->signInAsMember();

        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::CERTIFICATIONS);

        $this->assertStringContainsString('You hold no certifications yet.', $card);
        $this->assertStringContainsString('<a href="http://localhost/portal/classes">See the classes</a>', $card);
    }

    public function test_a_guardian_reads_their_childs_certifications_and_the_card_is_left_out_where_the_server_refuses(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r7b26a466ce5ab62e47b0f43b18b711a7"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"r7b26a466ce5ab62e47b0f43b18b711a7"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => 'Sample Child']));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([['neededBy' => [['roleId' => A::id('steward'), 'name' => 'Shop steward']]] + self::holding('orient', 'Orientation', 'current', null)]));
        $this->api->respond('GET', '/api/v1/people/'.$child.'/certificationHoldings', 404, A::refusal('notFound', 'There is no such person.'));

        $card = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), ShowChild::CERTIFICATIONS);
        $refused = $this->get('/portal/profile/children/'.$child)->assertOk();

        $this->assertStringContainsString('Orientation', $card);
        $this->assertStringContainsString('Does not expire', $card);
        $this->assertStringNotContainsString('Your role', $card, 'A guardian reads no line of a role on their child\'s card.');
        $refused->assertDontSee('data-testid="childCertifications"', false)->assertDontSee('There is no such person.');
    }

    public function test_under_one_that_counts_and_carries_permissions_the_card_says_what_else_stops_when_it_runs_out(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings', 200, A::list([
            ['carries' => ['members.person.identify', 'members.personList.view', 'system.role.view'], 'carriedPermissions' => [self::carried('members.personList.view', 'List people'), self::carried('system.role.view', 'See the roles')], 'lastUsedAt' => null] + self::holding('guide', 'Orientation instructor', 'current', self::day('+30 days')),
            ['carries' => ['members.person.identify', 'members.personList.view'], 'carriedPermissions' => [self::carried('members.personList.view', 'List people')], 'lastUsedAt' => null] + self::holding('steward', 'Wood shop steward', 'expired', self::day('-3 days')),
            ['carries' => [], 'carriedPermissions' => [], 'lastUsedAt' => null] + self::holding('laser', 'Laser engraver', 'current', null),
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::CERTIFICATIONS);

        $this->assertSame(1, substr_count($card, 'data-testid="certificationLoses"'), 'Only the one that counts and carries permissions says it.');
        $this->assertStringContainsString('When it expires you also lose:', $card);
        $this->assertSame(1, preg_match('#<li>List people</li>\s*<li>See the roles</li>#', $card), 'Each permission stands on a line of its own, in the server\'s words.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/permissions'), 'The holding\'s own words are drawn, and the catalogue is not read.');
    }

    public function test_a_guardian_reads_nothing_of_what_their_childs_certification_carries(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r7b26a466ce5ab62e47b0f43b18b711a7"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"r7b26a466ce5ab62e47b0f43b18b711a7"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => 'Sample Child']));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([
            ['carries' => ['members.person.identify', 'members.personList.view'], 'lastUsedAt' => null] + self::holding('guide', 'Orientation instructor', 'current', self::day('+30 days')),
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), ShowChild::CERTIFICATIONS);

        $this->assertStringContainsString('Orientation instructor', $card);
        $this->assertStringNotContainsString('data-testid="certificationLoses"', $card);
    }

    public function test_under_one_that_a_role_of_theirs_needs_the_card_says_the_role_stops_working_when_it_runs_out(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings', 200, A::list([
            ['neededBy' => [['roleId' => A::id('steward'), 'name' => 'Shop steward'], ['roleId' => A::id('keyholder'), 'name' => 'Keyholder']]] + self::holding('laser', 'Laser engraver', 'current', self::day('+30 days')),
            array_diff_key(self::holding('wood', 'Wood shop', 'current', null), ['neededBy' => true]),
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::CERTIFICATIONS);

        $this->assertSame(2, substr_count($card, 'data-testid="certificationStopsRole"'), 'Nothing is said where the server leaves the roles out.');
        $this->assertStringContainsString('Your role Shop steward stops working when it expires.', $card);
        $this->assertStringContainsString('Your role Keyholder stops working when it expires.', $card);
    }

    public function test_under_each_certification_its_documents_are_links_to_their_pages_and_nothing_where_it_has_none(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings', 200, A::list([
            ['documents' => [self::document('sawProcedure', 'Track saw procedure', false), self::document('sawRules', 'Shop rules', true)]] + self::holding('saw', 'Track saw', 'current', self::day('+30 days')),
            self::holding('laser', 'Laser engraver', 'current', null),
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::CERTIFICATIONS);

        $this->assertSame(1, substr_count($card, 'data-testid="certificationDocuments"'), 'A certification that carries none draws nothing.');
        $this->assertSame(2, substr_count($card, 'data-testid="certificationDocumentsLink"'));
        $this->assertStringContainsString('<a href="http://localhost/portal/documents/'.A::id('sawProcedure').'" data-testid="certificationDocumentsLink">Track saw procedure</a>', $card);
        $this->assertStringContainsString('<a href="http://localhost/portal/documents/'.A::id('sawRules').'" data-testid="certificationDocumentsLink">Shop rules</a>', $card);
        $this->assertLessThan(strpos($card, 'Laser engraver'), strpos($card, 'Shop rules'), 'Each document stands under its own certification.');
    }

    public function test_a_guardian_reads_the_documents_of_their_childs_certification_the_same_way(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r7b26a466ce5ab62e47b0f43b18b711a7"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"r7b26a466ce5ab62e47b0f43b18b711a7"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => 'Sample Child']));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([
            ['documents' => [self::document('sawProcedure', 'Track saw procedure', false)]] + self::holding('saw', 'Track saw', 'current', null),
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), ShowChild::CERTIFICATIONS);

        $this->assertStringContainsString('<a href="http://localhost/portal/documents/'.A::id('sawProcedure').'" data-testid="certificationDocumentsLink">Track saw procedure</a>', $card);
    }

    /**
     * A permission a holding carries, with its short words, as the contract gives it.
     *
     * @param  string  $permission  The permission's key.
     * @param  string  $summary  Its short words.
     * @return array<string, string>
     */
    private static function carried(string $permission, string $summary): array
    {
        return ['permission' => $permission, 'summary' => $summary];
    }

    /**
     * A document another record presents, as the contract gives it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  bool  $mustBeSigned  Whether it must be signed.
     * @return array<string, mixed>
     */
    private static function document(string $word, string $title, bool $mustBeSigned): array
    {
        return ['id' => A::id($word), 'etag' => '"rd82a8c5e346448e7a811f8ff25bec47d"', 'title' => $title, 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => $mustBeSigned, 'linkUrl' => null];
    }

    /**
     * A holding of the person's, as the contract gives it.
     *
     * @param  string  $word  The word its certification's id is made from.
     * @param  string  $name  The certification's name.
     * @param  string  $state  Where it stands.
     * @param  ?string  $validUntil  The last day it counts; null where it never expires.
     * @param  ?array<string, mixed>  $revocation  Its revocation; null for none.
     * @param  ?array<string, mixed>  $refresher  Its refresher; null for none.
     * @return array<string, mixed>
     */
    private static function holding(string $word, string $name, string $state, ?string $validUntil, ?array $revocation = null, ?array $refresher = null): array
    {
        $moment = self::day('-1 year').'T12:00:00Z';

        return [
            'id' => A::id($word.'Holding'),
            'etag' => '"rf883dbfda007f7940b517ae33b2b4630"', 'person' => ['id' => A::id('member'), 'etag' => '"r7646dc93c3d4d08a2b4e44cd4dc009ca"', 'name' => 'Sample Member'], 'certification' => ['id' => A::id($word), 'etag' => '"rd82a8c5e346448e7a811f8ff25bec47d"', 'name' => $name],
            'state' => $state, 'validFrom' => self::day('-1 year'), 'validUntil' => $validUntil,
            'renewableFrom' => $validUntil === null ? null : self::day('-40 days'), 'renewableUntil' => $validUntil === null ? null : self::day('+110 days'),
            'documents' => [], 'area' => null, 'lastGrant' => ['id' => A::id($word.'Grant'), 'etag' => '"r53d2b93be756a1298a998b7a6a84be7b"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => $moment, 'periodStartsOn' => self::day('-1 year'), 'sourceSession' => null, 'unmetRequirements' => null],
            'refresher' => $refresher, 'revocation' => $revocation, 'neededBy' => [], 'createdAt' => $moment, 'updatedAt' => $moment,
        ];
    }
}
