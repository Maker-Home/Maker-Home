<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Services\Contract\ContractFiles;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A record mentioned inside another is given in one shape, the reference, named in `x-references` (API-1).
 */
#[Group('rules')]
final class ReferencesTest extends TestCase
{
    /** Where the contract names the reference's shape. */
    private const string REFERENCE = '#/components/schemas/reference';

    /**
     * The shapes that are an id and a name or a title and no mention of one record, each with the reason no
     * reference can stand in for it. None is added to this list without its reason.
     */
    private const array NOT_A_MENTION = [
        // A thing of an outside system a plugin's setting is picked as, by that system's id: no record here.
        'pluginSettingChoice' => 'outside',
        // A private field of the person's own app data, of the class profile, which a reference never carries.
        'appDataClient' => 'classed',
        // A category or a program: a reference names one type of record.
        'sessionNamed' => 'two types',
        // The item of the list of categories anyone reads: the record itself, not a mention in another.
        'categoryHeading' => 'the record',
        // A record of any type a list holds, by its id or by its key, named as the list shows it.
        'listNeighbor' => 'any type',
        // A plan, a role, a certification or a session a set of people names.
        'peopleSetRecord' => 'any type',
        // A record of any type that retiring an area would move.
        'retirementItem' => 'any type',
        // The agreement's title as it stood when the grant was made, not its name now.
        'unmetRequirementDocument' => 'a past name',
    ];

    /**
     * The shapes that keep an id beside a name of the same stem, each because the name is not the name of the record
     * the id names, so no reference could hold the two.
     */
    private const array PAIRS_KEPT = [
        // The client is the registered client a frontend's key serves; the name is the program that made the key's
        // last call, as its User-Agent stated it.
        'integrationKey' => 'client',
        // The id is the one happening the delivery carried; the name is the catalogue name of the hook's type.
        'webhookDelivery' => 'hook',
        // The id is the chat service's own for a channel; the name is the one it gives the channel. Neither is a record here.
        'createDirectorySyncRequest' => 'channel',
        'directorySync' => 'channel',
    ];

    public function test_every_field_that_holds_a_reference_names_the_type_it_mentions(): void
    {
        $unnamed = [];
        foreach (self::schemas() as $name => $schema) {
            // A page of references names its items' type by the operation that lists them.
            if ($name === 'referenceList') {
                continue;
            }
            foreach ((array) ($schema['properties'] ?? []) as $field => $property) {
                $encoded = (string) json_encode($property);
                if (str_contains($encoded, '"'.str_replace('/', '\/', self::REFERENCE).'"') && ! is_string(((array) $property)['x-references'] ?? null)) {
                    $unnamed[] = $name.'.'.$field;
                }
            }
        }

        $this->assertSame([], $unnamed, 'A field that holds a reference declares #[References] with the type it mentions.');
    }

    public function test_no_shape_but_the_reference_is_only_an_id_and_a_name(): void
    {
        $alike = [];
        foreach (self::schemas() as $name => $schema) {
            $fields = array_values(array_diff(array_keys((array) ($schema['properties'] ?? [])), ['etag']));
            sort($fields);
            if ($name !== 'reference' && ! array_key_exists($name, self::NOT_A_MENTION) && in_array($fields, [['id', 'name'], ['id', 'title']], true)) {
                $alike[] = $name;
            }
        }

        $this->assertSame([], $alike, 'A record mentioned by its id and name is given as a reference.');
    }

    public function test_no_shape_gives_a_name_beside_an_id(): void
    {
        $pairs = [];
        foreach (self::schemas() as $name => $schema) {
            $fields = array_keys((array) ($schema['properties'] ?? []));
            foreach ($fields as $field) {
                $stem = str_ends_with((string) $field, 'Id') ? substr((string) $field, 0, -2) : null;
                if ($stem === null || $stem === '' || (self::PAIRS_KEPT[$name] ?? null) === $stem) {
                    continue;
                }
                foreach (['Name', 'Title'] as $suffix) {
                    if (in_array($stem.$suffix, $fields, true)) {
                        $pairs[] = $name.'.'.$field.'+'.$stem.$suffix;
                    }
                }
            }
        }

        $this->assertSame([], $pairs, 'A record mentioned by its id with its name beside it is given as one reference.');
    }

    public function test_no_shape_gives_an_id_beside_the_record_it_names_but_one_read_alone(): void
    {
        $this->assertSame([], self::idsBesideTheirRecord(self::schemas()), 'A shape that names a record gives it once: by its id, or whole where its read alone gives it.');
    }

    public function test_the_walk_fails_an_id_beside_its_record_and_passes_one_beside_a_record_read_alone(): void
    {
        $schemas = [
            'sketch' => ['properties' => ['sessionId' => ['type' => 'string'], 'session' => ['$ref' => '#/components/schemas/session']]],
            'sketchReadAlone' => ['properties' => ['sessionId' => ['type' => 'string'], 'session' => ['$ref' => '#/components/schemas/session', 'x-readAlone' => true]]],
        ];

        $this->assertSame(['sketch.sessionId+session'], self::idsBesideTheirRecord($schemas));
    }

    /**
     * The shapes that give `<name>Id` beside `<name>`, but where `<name>` is marked `x-readAlone`: the record's
     * read gives it whole, and its rows only the id.
     *
     * @param  array<string, array<string, mixed>>  $schemas  The named shapes.
     * @return list<string>
     */
    private static function idsBesideTheirRecord(array $schemas): array
    {
        $pairs = [];
        foreach ($schemas as $name => $schema) {
            $properties = (array) ($schema['properties'] ?? []);
            foreach ($properties as $field => $property) {
                $stem = str_ends_with((string) $field, 'Id') ? substr((string) $field, 0, -2) : '';
                if ($stem !== '' && array_key_exists($stem, $properties) && (((array) $properties[$stem])['x-readAlone'] ?? null) !== true) {
                    $pairs[] = $name.'.'.$field.'+'.$stem;
                }
            }
        }

        return $pairs;
    }

    /**
     * The committed contract's named shapes.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function schemas(): array
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');

        /** @var array<string, array<string, mixed>> */
        return (array) $contract['components']['schemas'];
    }
}
