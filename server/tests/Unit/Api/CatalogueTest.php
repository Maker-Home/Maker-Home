<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Level;
use App\Services\Contract\CatalogueBlock;
use Tests\TestCase;
use Tests\Unit\Api\Catalogue\HardwareLayouts;
use Tests\Unit\Api\Catalogue\HardwareTypes;
use Tests\Unit\Api\Catalogue\Hooks;
use Tests\Unit\Api\Catalogue\PermissionTables;
use Tests\Unit\Api\Catalogue\Queues;
use Tests\Unit\Api\Catalogue\RateLimitClasses;
use Tests\Unit\Api\Catalogue\RefusalCodes;
use Tests\Unit\Api\Catalogue\Scopes;
use Tests\Unit\Api\Catalogue\VisibilityClasses;

/**
 * The facts the contract's catalogues give, `x-catalogues` (docs/design.md API-10), are the ones written
 * by hand in the tables under `Catalogue/`: where each permission sits and what else gives it and marks
 * it, which relationships hold only while a person is under 18, who sees each visibility class, what each
 * scope carries and whether it reaches another person's records, each refusal code's status, what each
 * rate limit class counts, each queue's starting role and what its items tell of their person, each
 * hook's area, what each type of hardware states, and the permissions each layout of a screen needs. So a permission moved to another level, a relationship let past a person's
 * eighteenth birthday, a class shown to more people or a key let to a key alone fails here by name, and is changed in
 * its table in the same change, where a review sees it. A value with no row, and a row with no value,
 * fail too.
 */
final class CatalogueTest extends TestCase
{
    /** The areas, in the catalogue's order. */
    private const array AREAS = ['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'];

    /**
     * The relationships to a record, in the catalogue's order, each with whether it holds only while a
     * person is under 18 (PRM-15, AGE-8), which decides who sees what.
     *
     * @var array<string, array{onlyUnder18: bool}>
     */
    private const array RELATIONSHIPS = [
        'own' => ['onlyUnder18' => false],
        'payer' => ['onlyUnder18' => false],
        'householdAdult' => ['onlyUnder18' => false],
        'householdUnder18' => ['onlyUnder18' => true],
        'guardian' => ['onlyUnder18' => true],
        'child' => ['onlyUnder18' => true],
        'queueRole' => ['onlyUnder18' => false],
        'audience' => ['onlyUnder18' => false],
        'scopeSubject' => ['onlyUnder18' => false],
        'agreementManager' => ['onlyUnder18' => false],
        'certificationSteward' => ['onlyUnder18' => false],
        'instructor' => ['onlyUnder18' => false],
        'courseInstructor' => ['onlyUnder18' => false],
        'student' => ['onlyUnder18' => false],
    ];

    /** The types of reauthentication, in the catalogue's order. */
    private const array REAUTHENTICATION = ['none', 'each', 'recent', 'recentForOthers'];

    /** @var array<string, mixed> */
    private array $catalogues;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->catalogues = $this->app->make(CatalogueBlock::class)->block();
    }

    public function test_each_permission_has_the_area_level_relationships_and_marks_its_table_gives(): void
    {
        $this->assertFacts(PermissionTables::all(), $this->catalogue('permissions'), static fn (array $entry): array => [
            'area' => $entry['area'],
            'level' => $entry['level'],
            'relationships' => $entry['relationships'] ?? [],
            'readsPersonalData' => $entry['readsPersonalData'] ?? false,
            'heldInGoodStanding' => $entry['heldInGoodStanding'] ?? false,
            'mayBeLimitedTo' => $entry['mayBeLimitedTo'] ?? [],
        ]);
    }

    public function test_the_areas_levels_and_relationships_are_the_ones_written_here(): void
    {
        $this->assertSame(self::AREAS, $this->catalogue('areas'));
        $this->assertSame(array_keys(self::RELATIONSHIPS), array_keys($this->catalogue('relationships')));
        $this->assertFacts(self::RELATIONSHIPS, $this->catalogue('relationships'), static fn (array $entry): array => [
            'onlyUnder18' => $entry['onlyUnder18'] ?? false,
        ]);
        $this->assertTrue(Level::Manage->includes(Level::View));
        $this->assertFalse(Level::View->includes(Level::Edit));
    }

    public function test_each_visibility_class_is_seen_by_whom_its_table_says(): void
    {
        $this->assertFacts(VisibilityClasses::ROWS, $this->catalogue('visibilityClasses'), static fn (array $entry): array => $entry['seenBy']);
    }

    public function test_reauthentication_is_the_types_written_here_and_each_scope_carries_what_its_table_says(): void
    {
        $this->assertSame(self::REAUTHENTICATION, array_keys($this->catalogue('reauthentication')));
        $this->assertFacts(Scopes::ROWS, $this->catalogue('scopes'), static fn (array $entry): array => [
            'carriesRoles' => $entry['carriesRoles'],
            'canReauthenticate' => $entry['canReauthenticate'],
            'reachesOthers' => $entry['reachesOthers'] ?? null,
            'issuedForOneRecord' => $entry['issuedForOneRecord'] ?? null,
            'area' => $entry['area'] ?? null,
            'changes' => $entry['changes'] ?? false,
        ]);
    }

    public function test_each_refusal_code_has_the_status_its_table_gives(): void
    {
        $this->assertFacts(RefusalCodes::ROWS, $this->catalogue('refusalCodes'), static fn (array $entry): mixed => $entry['status']);
    }

    public function test_each_rate_limit_class_counts_by_what_its_table_says(): void
    {
        $this->assertFacts(RateLimitClasses::ROWS, $this->catalogue('rateLimitClasses'), static fn (array $entry): mixed => $entry['countedBy']);
    }

    public function test_each_queue_starts_with_the_role_and_tells_what_its_table_gives_and_each_hook_is_in_its_tables_area(): void
    {
        $this->assertFacts(Queues::ROWS, $this->catalogue('queues'), static fn (array $entry): array => [
            'startingRole' => $entry['startingRole'],
            'tells' => $entry['tells'] ?? null,
        ]);
        $this->assertFacts(Hooks::ROWS, $this->catalogue('hooks'), static fn (array $entry): mixed => $entry['area']);
    }

    public function test_each_hardware_type_states_what_its_table_gives_and_each_layout_needs_its_tables_permissions(): void
    {
        $this->assertFacts(HardwareTypes::ROWS, $this->catalogue('hardwareTypes'), static fn (array $entry): array => [
            'permissions' => $entry['permissions'],
            'locationTypes' => $entry['locationTypes'],
            'heartbeatIntervalSeconds' => $entry['heartbeatIntervalSeconds'],
            'buildingNetworkOnly' => $entry['buildingNetworkOnly'],
            'layouts' => $entry['layouts'],
        ]);
        $this->assertFacts(HardwareLayouts::ROWS, $this->catalogue('hardwareLayouts'), static fn (array $entry): mixed => $entry['permissions']);
        foreach ($this->catalogue('hardwareLayouts') as $layout => $entry) {
            $this->assertNotSame('', $entry['meaning'] ?? '', "The layout {$layout} says what it shows.");
        }
    }

    /**
     * One catalogue as the contract writes it.
     *
     * @param  string  $name  Its key under `x-catalogues`.
     * @return array<mixed>
     */
    private function catalogue(string $name): array
    {
        $catalogue = $this->catalogues[$name] ?? null;
        $this->assertIsArray($catalogue, "The contract has the catalogue {$name}.");

        return $catalogue;
    }

    /**
     * Assert that a catalogue holds exactly the table's values, each with the table's facts, naming the
     * value and the fact that differs.
     *
     * @param  array<string, mixed>  $table  The table: each value to its facts, or to its one fact.
     * @param  array<mixed>  $catalogue  The catalogue as the contract writes it.
     * @param  \Closure(array<string, mixed>): mixed  $facts  The facts of one of the catalogue's entries, shaped as the table's row.
     */
    private function assertFacts(array $table, array $catalogue, \Closure $facts): void
    {
        $this->assertSame([], array_values(array_diff(array_keys($catalogue), array_keys($table))), 'Values in the catalogue with no row in the table.');
        $this->assertSame([], array_values(array_diff(array_keys($table), array_keys($catalogue))), 'Rows in the table with no value in the catalogue.');
        foreach ($table as $value => $expected) {
            $entry = $catalogue[$value];
            $this->assertIsArray($entry);
            /** @var array<string, mixed> $entry */
            $actual = $facts($entry);
            if (is_array($expected) && is_array($actual) && ! array_is_list($expected)) {
                foreach ($expected as $fact => $wanted) {
                    $this->assertSame($wanted, $actual[$fact] ?? null, "{$value}: {$fact}");
                }
                $this->assertSame(array_keys($expected), array_keys($actual), "{$value}: the facts");
            } else {
                $this->assertSame($expected, $actual, $value);
            }
        }
    }
}
