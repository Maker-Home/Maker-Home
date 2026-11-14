<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Contract\CatalogueBlock;
use App\Support\Api\RefusalResponse;
use Tests\TestCase;

/**
 * The contract's catalogues, `x-catalogues`, are written from the catalogue enums (docs/design.md API-10):
 * each holds every case of its enum, in its order, with the facts the enum gives each entry.
 */
final class CatalogueTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $catalogues;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->catalogues = $this->app->make(CatalogueBlock::class)->block();
    }

    public function test_the_permissions_are_the_contracts_with_their_area_level_relationships_and_personal_data(): void
    {
        $catalogue = $this->catalogue('permissions');
        $this->assertSame(array_keys($catalogue), $this->values(Permission::cases()));
        foreach (Permission::cases() as $permission) {
            $entry = $catalogue[$permission->value];
            $this->assertSame($entry['area'], $permission->area()->value, $permission->value);
            $this->assertSame($entry['level'] === 'apart' ? null : $entry['level'], $permission->level()?->value, $permission->value);
            $this->assertSame($entry['relationships'] ?? [], $this->values($permission->relationships()), $permission->value);
            $this->assertSame($entry['readsPersonalData'] ?? false, $permission->readsPersonalData(), $permission->value);
        }
    }

    public function test_the_areas_levels_and_relationships_are_the_contracts(): void
    {
        $this->assertSame($this->catalogue('areas'), $this->values(Area::cases()));
        $this->assertSame(array_keys($this->catalogue('relationships')), $this->values(Relationship::cases()));
        $under18 = array_keys(array_filter($this->catalogue('relationships'), static fn (mixed $entry): bool => is_array($entry) && ($entry['onlyUnder18'] ?? false) === true));
        $this->assertSame(['householdUnder18', 'guardian', 'child'], $under18, 'The catalogue says which relationships hold only while a person is under 18.');
        $this->assertTrue(Level::Manage->includes(Level::View));
        $this->assertFalse(Level::View->includes(Level::Work));
    }

    public function test_the_rate_limit_classes_are_the_contracts_with_what_each_is_counted_by(): void
    {
        $catalogue = $this->catalogue('rateLimitClasses');
        $this->assertSame(array_keys($catalogue), $this->values(RateLimitClass::cases()));
        foreach (RateLimitClass::cases() as $class) {
            $this->assertSame($catalogue[$class->value]['countedBy'], $this->values($class->countedBy()), $class->value);
        }
        $counted = array_values(array_unique(array_merge(...array_map(static fn (array $entry): array => $entry['countedBy'], array_values($catalogue)))));
        $this->assertEqualsCanonicalizing($counted, $this->values(CountedBy::cases()));
    }

    public function test_fresh_proof_and_the_scopes_are_the_contracts(): void
    {
        $this->assertSame(array_keys($this->catalogue('freshProof')), $this->values(FreshProof::cases()));
        $scopes = $this->catalogue('scopes');
        $this->assertSame(array_keys($scopes), $this->values(TokenScope::cases()));
        foreach (TokenScope::cases() as $scope) {
            $this->assertSame($scopes[$scope->value]['carriesRoles'], $scope->carriesRoles());
            $this->assertSame($scopes[$scope->value]['canGiveFreshProof'], $scope->canGiveFreshProof());
        }
    }

    public function test_the_visibility_classes_are_the_contracts_with_who_sees_each(): void
    {
        $catalogue = $this->catalogue('visibilityClasses');
        $this->assertSame(array_keys($catalogue), $this->values(VisibilityClass::cases()));
        foreach (VisibilityClass::cases() as $class) {
            $this->assertSame($catalogue[$class->value]['seenBy']['relationships'], $this->values($class->seenThrough()), $class->value);
            $this->assertSame($catalogue[$class->value]['seenBy']['permission'], $class->seenWith()->value, $class->value);
        }
    }

    public function test_the_hooks_and_queues_are_the_contracts(): void
    {
        $hooks = $this->catalogue('hooks');
        $this->assertSame(array_keys($hooks), $this->values(HookName::cases()));
        foreach (HookName::cases() as $hook) {
            $this->assertSame($hooks[$hook->value]['area'], $hook->area()->value, $hook->value);
        }
        $queues = $this->catalogue('queues');
        $this->assertSame(array_keys($queues), $this->values(QueueKey::cases()));
        foreach (QueueKey::cases() as $queue) {
            $this->assertSame($queues[$queue->value]['startingRole'], $queue->startingRole());
        }
    }

    public function test_the_refusal_codes_are_the_contracts_each_with_its_status(): void
    {
        $catalogue = $this->catalogue('refusalCodes');
        $this->assertSame(array_keys($catalogue), $this->values(RefusalCode::cases()));
        foreach (RefusalCode::cases() as $code) {
            $this->assertSame($catalogue[$code->value]['status'], RefusalResponse::statusOf($code->kind()), $code->value);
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
     * The values of enum cases, in order.
     *
     * @param  list<\BackedEnum>  $cases  The cases.
     * @return list<int|string>
     */
    private function values(array $cases): array
    {
        return array_map(static fn (\BackedEnum $case): int|string => $case->value, $cases);
    }
}
