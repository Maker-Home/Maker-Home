<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionPlaceType;
use App\Services\Certifications\Certifications;
use App\Support\Certifications\CertificationDetails;
use App\Support\Sessions\SessionPlaceInput;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\MailingListFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\ProgramFixture;
use Database\Fixtures\SessionFixture;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Reports\ReportsTestCase;

/**
 * Every filter and every order of a list that the contract says asks a permission is refused to a caller
 * without it (docs/design.md API-5, SEC-10, SEC-28): for each query field of a list, and of a neighbors
 * read, that carries `x-shownWith`, and for each value of `sort` its map names, a key that holds the
 * list's own permission and every other permission the list's filters ask, but not that one, is refused
 * `permissionMissing` naming it; a neighbors read whose path names a record the key may not be given
 * without that permission is answered not found, as it is with no filter at all. The test walks the committed contract, which a test of the default run
 * holds to what the code declares, so a filter declared later is held to it with no line added here. A
 * list that leaves out the rows a caller may not be given before it is paged is let off by name, with
 * its reason. A list whose own permission only a relationship gives, never a role, is called by no key,
 * and is passed over.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ListFilterRefusalsTest extends ReportsTestCase
{
    /** The lists that leave out before paging every row a filter could tell of, by operation, with the reason. */
    private const array DROPPED_BEFORE_PAGING = [
        'listAllPersonalTokens' => 'It leaves out every token whose person\'s sign-in the caller is not shown before the page is cut, so neither a page nor its cursor tells how many a filter keeps beside them, and a caller who sees only their own sign-in still lists their own tokens by it.',
        'listLegacySubscriptions' => 'It fills each page with the subscriptions the caller may be given, reading on past those whose person they may not see, so neither a page nor its cursor tells how many a filter keeps beside them.',
    ];

    /** The filters that name a program whose certifications' holdings their permission shows. */
    private const array OF_A_GRANTING_PROGRAM = ['completedProgramId', 'notCompletedProgramId'];

    #[Group('slow')]
    public function test_each_filter_and_order_that_asks_a_permission_is_refused_to_a_key_without_it_naming_it(): void
    {
        $this->reauthentications->given = true;
        $contract = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($contract);
        $checked = [];
        $unreached = [];
        $letOff = [];
        foreach ($contract['paths'] as $path => $operations) {
            $operation = $operations['get'] ?? null;
            if (! is_array($operation)) {
                continue;
            }
            $asked = $this->asked($operation, $contract);
            if ($asked === []) {
                continue;
            }
            $uri = $this->uri((string) $path);
            // A public list has no permission of its own: its key holds only what its other filters ask.
            $own = (string) ($operation['x-permission'] ?? 'public') === 'public' ? [] : [(string) $operation['x-permission']];
            if (($own === [] && isset($operation['x-builtIn'])) || ($own !== [] && ! Permission::from($own[0])->isGrantable())) {
                // Only a relationship gives the list's permission, never a role, so no key holds it and no key calls the list.
                $unreached[] = (string) $operation['operationId'];

                continue;
            }
            $everyOther = array_values(array_unique(array_merge(...array_map(static fn (array $one): array => $one['permissions'], $asked))));
            foreach ($asked as $one) {
                $name = "{$operation['operationId']} {$one['field']}";
                if (isset(self::DROPPED_BEFORE_PAGING[$operation['operationId']])) {
                    $letOff[$operation['operationId']] = $operation['operationId'];

                    continue;
                }
                // A key holds no mine key, which a relationship alone gives.
                $held = array_values(array_filter(array_diff([...$own, ...$everyOther], $one['permissions']), static fn (string $permission): bool => Permission::from($permission)->isGrantable()));
                if ($held === []) {
                    // A key holds at least one permission: one that shows nothing of the list.
                    $held = [Permission::SystemSettingView->value];
                }
                $key = $this->key(array_map(static fn (string $permission): Permission => Permission::from($permission), $held));
                $query = [$one['query'] => $one['value']];
                if (in_array($one['query'], self::OF_A_GRANTING_PROGRAM, true)) {
                    // Asked of a program that grants a certification, whose holdings the permission shows.
                    $query[$one['query']] = $this->grantingProgram();
                }
                $response = $this->callOperation('GET', $uri.'?'.http_build_query($query), null, $key);
                if ($uri !== $path && in_array($response->getStatusCode(), [403, 404], true)) {
                    // The record the path names is refused to the key whatever it asks, or names none (the id a test
                    // gives where it cannot make the record): the filter is never reached.
                    $bare = $this->callOperation('GET', $uri, null, $key);
                    if ($bare->getStatusCode() === $response->getStatusCode()) {
                        $this->assertSame($bare->getContent(), $response->getContent(), "{$name} is refused at its record, as the list without the filter is.");
                        $unreached[] = $name;

                        continue;
                    }
                }

                $this->assertSame(403, $response->getStatusCode(), "{$name} ({$one['query']}={$one['value']}) is refused to a key without ".implode(' or ', $one['permissions']).': '.$response->getContent());
                $this->assertSame('permissionMissing', $response->json('error.code'), $name);
                $this->assertContains($response->json('error.permission'), $one['permissions'], "{$name} names the permission that shows its field.");
                $checked[] = $name;
            }
        }

        $this->assertContains('listPeople sort=legalName', $checked);
        $this->assertContains('listPeople sort=createdAt', $checked);
        $this->assertContains('listAccessRecords toolId', $checked);
        $this->assertContains('listItemWaitlistEntries state', $checked);
        $this->assertContains('listRecurringItems expiringBefore', $checked);
        $this->assertContains('listSessions firstOfRunId', $checked);
        $this->assertContains('readPersonNeighbors savedMethod', $checked, 'A neighbors read whose record the key reaches refuses the filter itself.');
        $this->assertNotContains('listPeople sort=legalName', $unreached);
        $this->assertSame(array_keys(self::DROPPED_BEFORE_PAGING), array_values($letOff), 'Each list let off has a filter the contract says asks a permission.');
    }

    /**
     * What a list's filters and orders ask: each query field with `x-shownWith`, with a value its schema
     * takes, and each value of `sort` its map names.
     *
     * @param  array<string, mixed>  $operation  The operation, as the contract writes it.
     * @param  array<string, mixed>  $contract  The contract.
     * @return list<array{field: string, query: string, value: string, permissions: list<string>}> `field` names it, `sort=<value>` for an order.
     */
    private function asked(array $operation, array $contract): array
    {
        $asked = [];
        foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
            if (! is_array($parameter) || ! isset($parameter['x-shownWith'])) {
                continue;
            }
            $shownWith = $parameter['x-shownWith'];
            if ($parameter['name'] === 'sort') {
                $this->assertIsArray($shownWith);
                foreach ($shownWith as $value => $permissions) {
                    $asked[] = ['field' => "sort={$value}", 'query' => 'sort', 'value' => (string) $value, 'permissions' => (array) $permissions];
                }

                continue;
            }
            $asked[] = ['field' => (string) $parameter['name'], 'query' => (string) $parameter['name'], 'value' => $this->valueOf((array) $parameter['schema'], $contract), 'permissions' => (array) $shownWith];
        }

        return array_map(static fn (array $one): array => [...$one, 'permissions' => array_values(array_map(strval(...), $one['permissions']))], $asked);
    }

    /**
     * A value a query field's schema takes.
     *
     * @param  array<mixed>  $schema  The field's schema.
     * @param  array<string, mixed>  $contract  The contract, for a named schema.
     */
    private function valueOf(array $schema, array $contract): string
    {
        if (is_string($schema['$ref'] ?? null)) {
            $schema = (array) $contract['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))];
        }
        if (is_array($schema['enum'] ?? null)) {
            return (string) $schema['enum'][0];
        }

        return match (true) {
            ($schema['type'] ?? null) === 'boolean' => 'true',
            ($schema['format'] ?? null) === 'date' => now()->format('Y-m-d'),
            ($schema['format'] ?? null) === 'date-time' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            is_string($schema['pattern'] ?? null) && preg_match('/^\^\((?:\?:)?([A-Za-z]+)\|/', $schema['pattern'], $first) === 1 => $first[1],
            is_string($schema['pattern'] ?? null) => $this->ids->next()->value,
            default => str_repeat('a', max(2, (int) ($schema['minLength'] ?? 1))),
        };
    }

    /**
     * A path with each of its records made.
     *
     * @param  string  $path  The path, as the contract writes it.
     */
    private function uri(string $path): string
    {
        return (string) preg_replace_callback('/\{([A-Za-z]+)\}/', fn (array $match): string => match ($match[1]) {
            'personId' => $this->app->make(PersonFixture::class)->person()->public_id,
            'membershipId' => $this->app->make(MembershipFixture::class)->inGoodStanding()->public_id,
            'invoiceId' => $this->app->make(LedgerFixture::class)->invoice()->public_id,
            'paymentId' => $this->app->make(LedgerFixture::class)->pay($this->app->make(LedgerFixture::class)->invoice())->public_id,
            // A charge, an order to give money back, a dispute or a case of a failed payment needs a payment
            // plugin's charge carried out or a case opened, and a block from registering needs classes missed. An
            // id that names none is answered as the step for records answers it, so the filter of such a read is
            // held by its list's own case.
            'chargeId', 'refundOrderId', 'disputeId', 'recoveryCaseId', 'registrationBlockId', 'recurringItemId' => $this->ids->next()->value,
            'itemId' => $this->app->make(ItemFixture::class)->item()->public_id,
            // A list closed to the public, which the key without the permission is refused as reading it is.
            'mailingListId' => $this->app->make(MailingListFixture::class)->subscribed(false)->public_id,
            // An announcement needs its broadcast; an id that names none is answered as the step for records answers it.
            'announcementId' => $this->ids->next()->value,
            'programId' => $this->app->make(ProgramFixture::class)->forMembers()->public_id,
            'sessionId' => $this->app->make(SessionFixture::class)->event('An event a test gives', [$this->app->make(CategoryFixture::class)->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'A bench a test gives'), now()->addDays(3)->toDateTimeImmutable(), publish: false)->public_id,
            default => self::fail("No record is made for the path's {$match[1]}: name how one is made."),
        }, $path);
    }

    /**
     * The id of a program that grants a certification of its own.
     */
    private function grantingProgram(): string
    {
        $program = $this->app->make(ProgramFixture::class)->forMembers();
        $this->app->make(Certifications::class)->create(new CertificationDetails('Sample completion '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], $program, null));

        return $program->public_id;
    }
}
