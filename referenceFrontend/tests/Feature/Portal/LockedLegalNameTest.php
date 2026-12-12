<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A legal name an ID check accepted, on the member's own profile and on a guardian's page of a child, each
 * a page that is its form (docs/design.md MEM-13): it is drawn disabled with its value, says it was checked
 * against the ID and that an admin changes it, and is not sent: the form does not offer it, so a name sent
 * anyway is not read; a post that also forges the name as drawn carries it on, and the API refuses it. The member's own form names the day of the check, read from their
 * own checks, in the organization's time zone, which these tests sign in with as UTC; a guardian may not
 * read a child's checks, so the child's form names no day.
 */
final class LockedLegalNameTest extends PortalTestCase
{
    /**
     * One ID check as the API answers it, made by somebody else.
     *
     * @param  string  $personId  Whose check it is.
     * @param  string  $relative  How long ago it was made.
     * @return array<string, mixed>
     */
    private static function check(string $personId, string $relative): array
    {
        return [
            'id' => A::id('check'),
            'etag' => '"r386dbbf9b2c2fa1d6d59139d90c89027"',
            'personId' => $personId,
            'documentType' => 'passport',
            'checkedBy' => ['id' => A::id('checker'), 'etag' => '"r4ba55680db78a68aaac1a33673f3bd0c"', 'name' => 'Sample Checker'],
            'checkedAt' => CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d\\TH:i:s\\Z'),
        ];
    }

    public function test_the_members_locked_legal_name_is_drawn_disabled_with_the_day_and_is_not_sent(): void
    {
        $this->signInAsMember(['legalName' => 'Sample Member Legal', 'legalNameLocked' => true]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['legalName' => 'Sample Member Legal', 'legalNameLocked' => true]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/identityChecks', 200, ['items' => [self::check($this->personId, '-3 days')], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 422, A::refusal('legalNameLocked', 'Your legal name was checked against your ID, so only an admin can change it.'));
        $day = CarbonImmutable::now('UTC')->modify('-3 days')->format('j M Y');

        $form = $this->get('/portal/profile')->assertOk();
        $sent = ['displayName' => 'Sam', 'legalName' => 'Someone Else'] + self::sentAsDrawn((string) $form->getContent(), 'profileForm');
        $this->patch('/portal/profile', $sent)->assertRedirect('http://localhost/portal/profile');
        $this->patch('/portal/profile', ['drawn' => ['legalName' => 'Sample Member Legal'] + $sent['drawn']] + $sent)->assertRedirect('http://localhost/portal/profile');

        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Member Legal"[^>]*disabled#', (string) $form->getContent());
        $form->assertSee('Checked against your ID on '.$day.'. An admin can change it.');
        $body = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('legalName', $body, 'A name sent with the form, which did not offer it, is not read.');
        $this->assertStringNotContainsString('name="drawn[legalName]"', (string) $form->getContent());
        $this->assertSame('Sam', $body['displayName'] ?? null, 'The display name is still sent.');
        $forged = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[1]['body'];
        $this->assertSame('Someone Else', $forged['legalName'] ?? null, 'A post that forges the name as drawn carries it on, and the API refuses it.');
    }

    public function test_a_legal_name_not_locked_is_drawn_to_be_typed_and_no_check_is_read(): void
    {
        $this->signInAsMember(['legalNameLocked' => false]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['legalNameLocked' => false]));

        $form = $this->get('/portal/profile')->assertOk();

        $this->assertDoesNotMatchRegularExpression('#name="legalName"[^>]*disabled#', (string) $form->getContent());
        $form->assertSee('As your government ID shows it.')->assertDontSee('Checked against');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/identityChecks'));
    }

    public function test_a_childs_locked_legal_name_is_drawn_disabled_without_a_day(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"ra94e809991136521a9861b51f7781f12"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"ra94e809991136521a9861b51f7781f12"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => 'Sample Child', 'legalName' => 'Sample Child Legal', 'legalNameLocked' => true]));

        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([]));

        $form = $this->get('/portal/profile/children/'.$child)->assertOk();

        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Child Legal"[^>]*disabled#', (string) $form->getContent());
        $form->assertSee('Checked against their ID. An admin can change it.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$child.'/identityChecks'));
    }
}
