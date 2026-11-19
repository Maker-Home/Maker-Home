<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\Level;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Items\Item;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Certifications\Certifications;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemDues;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemChange;
use App\Support\Ledger\DueItem;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The base of the tests of units included with a role or a certification (docs/design.md SVC-11): the
 * included units' base with roles made and given, areas a role is held for, certifications and holdings
 * of them from a day, an item with numbered units and some rows, and what the schedule bills.
 */
abstract class IncludedSourcesTestCase extends IncludedUnitsTestCase
{
    /**
     * A role that manages certifications, made for nobody.
     */
    protected function role(): Role
    {
        $levels = [];
        foreach (CatalogueArea::cases() as $area) {
            $levels[$area->value] = $area === CatalogueArea::Certifications ? Level::Manage : Level::None;
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition('Shop steward '.$this->unknownId()->value, new AreaLevels($levels), []));
    }

    /**
     * Give a person a role, for nobody.
     *
     * @param  Person  $person  Who holds it.
     * @param  Role  $role  The role.
     * @param  ?CarbonImmutable  $endsAt  When it ends; null for no end.
     * @param  ?HoldingLimit  $limit  The limit it carries; null for none.
     */
    protected function holds(Person $person, Role $role, ?CarbonImmutable $endsAt = null, ?HoldingLimit $limit = null): void
    {
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, $endsAt, ActedBy::system(), $limit));
    }

    /**
     * An area a role may be held for.
     */
    protected function area(): Area
    {
        $area = $this->app->make(Areas::class)->create('Wood shop '.$this->unknownId()->value, null, null);
        $this->assertInstanceOf(Area::class, $area);

        return $area;
    }

    /**
     * A certification granted by hand.
     *
     * @param  ?int  $validityDays  How many days a period lasts; null where it never expires.
     * @param  int  $renewalOpensDays  How many days before its end renewal opens.
     * @param  int  $renewableDays  How many days after its end it may still be renewed.
     */
    protected function certification(?int $validityDays, int $renewalOpensDays, int $renewableDays): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationFacts('Instructor '.$this->unknownId()->value, '', null, $validityDays, $renewalOpensDays, $renewableDays, [], null, null, true));
    }

    /**
     * A holding of a certification whose period starts on a day, brought in as an import brings one.
     *
     * @param  Person  $person  The holder.
     * @param  Certification  $certification  The certification.
     * @param  string  $startsOn  The first day of its period, `Y-m-d`.
     * @param  bool  $revoked  Whether it is revoked.
     */
    protected function certified(Person $person, Certification $certification, string $startsOn, bool $revoked = false): void
    {
        DB::transaction(static function () use ($person, $certification, $startsOn, $revoked): void {
            $holding = new CertificationHolding(['person_id' => $person->id, 'certification_id' => $certification->id, 'revoked_at' => $revoked ? CarbonImmutable::now() : null, 'revoked_by_person_id' => null, 'revocation_reason' => $revoked ? 'Withdrawn.' : null]);
            $holding->save();
            (new CertificationGrant(['certification_holding_id' => $holding->id, 'method' => GrantMethod::Import, 'granted_by_person_id' => null, 'event_id' => null, 'note' => null, 'granted_at' => CarbonImmutable::now(), 'period_starts_on' => $startsOn]))->save();
        });
    }

    /**
     * An item with six numbered units, offered by the year, with some rows of included units.
     *
     * @param  list<IncludedUnitInput>  $rows  Its rows.
     */
    protected function numberedItem(array $rows): Item
    {
        $item = $this->items->item(yearly: 6000, monthly: 600);
        for ($made = 0; $made < 6; $made++) {
            $this->items->unit($item);
        }
        if ($rows !== []) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Items::class)->change($item, new ItemChange(includedUnits: $rows)));
        }

        return $item;
    }

    /**
     * What the billing schedule bills a person on a day, by what each line is for.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<string>
     */
    protected function dueFor(Person $payer, string $day): array
    {
        return array_map(static fn (DueItem $due): string => $due->forId, $this->app->make(RecurringItemDues::class)->itemsDue($payer->public_id, $day, MembershipBiller::Here));
    }
}
