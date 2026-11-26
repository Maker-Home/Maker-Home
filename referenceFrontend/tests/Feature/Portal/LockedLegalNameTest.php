<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A legal name an ID check accepted, on the member's own profile form and on a guardian's form of a child
 * (docs/design.md MEM-13): it is drawn disabled with its value, says it was checked against the ID and that
 * an admin changes it, and is not sent. The member's own form names the day of the check, read from their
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
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['legalName' => 'Sample Member Legal', 'legalNameLocked' => true]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/identityChecks', 200, ['items' => [self::check($this->personId, '-3 days')], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));
        $day = CarbonImmutable::now('UTC')->modify('-3 days')->format('j M Y');

        $form = $this->get('/portal/profile/edit')->assertOk();
        $this->from('/portal/profile/edit')->patch('/portal/profile', [
            'displayName' => 'Sam',
            'drawn' => ['legalName' => 'Sample Member Legal', 'displayName' => 'Sample Member'],
            'etag' => self::MEMBER_TAG,
        ])->assertRedirect('http://localhost/portal/profile');

        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Member Legal"[^>]*disabled#', (string) $form->getContent());
        $form->assertSee('Checked against your ID on '.$day.'. An admin can change it.');
        $body = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('legalName', $body);
        $this->assertSame('Sam', $body['displayName'] ?? null, 'The display name is still sent.');
    }

    public function test_a_legal_name_not_locked_is_drawn_to_be_typed_and_no_check_is_read(): void
    {
        $this->signInAsMember(['legalNameLocked' => false]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['legalNameLocked' => false]));

        $form = $this->get('/portal/profile/edit')->assertOk();

        $this->assertDoesNotMatchRegularExpression('#name="legalName"[^>]*disabled#', (string) $form->getContent());
        $form->assertSee('As your government ID shows it.')->assertDontSee('Checked against');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/identityChecks'));
    }

    public function test_a_childs_locked_legal_name_is_drawn_disabled_without_a_day(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"ra94e809991136521a9861b51f7781f12"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"ra94e809991136521a9861b51f7781f12"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personAnswer($child, ['displayName' => 'Sample Child', 'legalName' => 'Sample Child Legal', 'legalNameLocked' => true]));

        $form = $this->get('/portal/profile/children/'.$child.'/edit')->assertOk();

        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Child Legal"[^>]*disabled#', (string) $form->getContent());
        $form->assertSee('Checked against their ID. An admin can change it.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$child.'/identityChecks'));
    }
}
