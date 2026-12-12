<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * Two marks of the catalogue's rows that a screen reads (docs/design.md PRM-10, PRM-15, AGE-8): which
 * relationships of a built-in permission hold only while the person is under 18, which the page of age bands
 * lists, and which permissions good standing gives, the every-record ones and the built-in ones, which the
 * Advanced view names "A member in good standing". Each is read as a client reads it, from `listPermissions`
 * page after page, and from the contract's catalogue, and the two agree.
 */
final class CatalogueMarksTest extends RegistrationsTestCase
{
    /**
     * Today's relationshipsUnder18, each old key's carried to the keys it became: every one a guardian's, as the
     * keys a guardian held for a minor before (a person's own record, their agreements, their registrations and
     * appeals), and the private-photo split's person photo beside them.
     */
    private const array UNDER_18 = [
        'events.eventRegistration.mine.acknowledgeNoShow' => ['guardian'],
        'events.eventRegistration.mine.cancel' => ['guardian'],
        'events.eventRegistration.mine.changePricingLevel' => ['guardian'],
        'events.eventRegistration.mine.create' => ['guardian'],
        'events.eventRegistration.mine.reissuePass' => ['guardian'],
        'events.eventRegistration.mine.view' => ['guardian'],
        'events.eventRegistrationMessage.mine.create' => ['guardian'],
        'events.eventRegistrationMessage.mine.view' => ['guardian'],
        'events.noShowAppeal.mine.create' => ['guardian'],
        'members.agreementSignature.mine.create' => ['guardian'],
        'members.agreementSignature.mine.view' => ['guardian'],
        'members.person.mine.edit' => ['guardian'],
        'members.person.mine.view' => ['guardian'],
        'members.personPhoto.mine.view' => ['guardian'],
        'members.violation.mine.view' => ['guardian'],
    ];

    /** What good standing gives: two keys for every record beside a role, and the two of a member's own referrals. */
    private const array GOOD_STANDING = ['access.tool.view', 'events.eventArea.view', 'members.personReferral.mine.view', 'members.referralCode.mine.edit'];

    public function test_the_list_of_permissions_carries_the_relationships_that_hold_under_18_and_what_good_standing_gives(): void
    {
        $items = $this->everyRow();

        $under18 = [];
        $standing = [];
        foreach ($items as $item) {
            if (isset($item['relationshipsUnder18'])) {
                $under18[$item['key']] = $item['relationshipsUnder18'];
            }
            if (($item['grantedInGoodStanding'] ?? false) === true) {
                $standing[] = $item['key'];
            }
        }
        ksort($under18);
        sort($standing);

        $this->assertSame(self::UNDER_18, $under18);
        $this->assertSame(self::GOOD_STANDING, $standing);
    }

    public function test_the_contracts_catalogue_carries_the_same_marks(): void
    {
        /** @var array<string, array<string, mixed>> $catalogue */
        $catalogue = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, flags: JSON_THROW_ON_ERROR)['x-catalogues']['permissions'];

        $under18 = array_filter(array_map(static fn (array $entry): mixed => $entry['relationshipsUnder18'] ?? null, $catalogue));
        ksort($under18);
        $standing = array_keys(array_filter($catalogue, static fn (array $entry): bool => ($entry['grantedInGoodStanding'] ?? false) === true));
        sort($standing);

        $this->assertSame(self::UNDER_18, $under18);
        $this->assertSame(self::GOOD_STANDING, $standing);
    }

    /**
     * Every row of `listPermissions`, read page after page by a holder of its permission.
     *
     * @return list<array<string, mixed>>
     */
    private function everyRow(): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantRoleWithPermissions($made['person'], [Permission::SystemRoleView]);
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/permissions?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $made['headers'])->assertStatus(200);
            $items = [...$items, ...(array) $page->json('items')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor) && count($items) <= count(Permission::cases()));

        /** @var list<array<string, mixed>> $items */
        return $items;
    }
}
