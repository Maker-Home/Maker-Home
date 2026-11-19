<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Certifications\HeldCertifications;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Items\IncludedUnitType;
use App\Models\Items\Item;
use App\Models\Permissions\Role;
use App\Services\Courses\Courses;
use App\Services\Items\IncludedUnits;
use App\Services\Items\Items;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\IncludedWith;
use App\Support\Items\ItemChange;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;

/**
 * The sample units included with a role and with a certification (docs/design.md SVC-11), made at the end
 * of a load, once the courses have their instructors: a Shop steward role, which manages certifications,
 * given to one sample member for the wood shop alone, includes two totes; and the instructor certification
 * of the first sample course that has one includes one locker. Each row is made where its item has none of
 * its type, so a second load makes nothing.
 */
final readonly class IncludedSourceSamples
{
    /** The sample role that includes totes. */
    public const string STEWARD_ROLE = 'Shop steward';

    /** How many totes it includes. */
    private const int STEWARD_UNITS = 2;

    /** The roster number of the member who holds it. */
    private const int STEWARD = 3;

    /** The sample area they hold it for, by its key in the set's words. */
    private const string STEWARD_AREA = 'woodShop';

    /** How many lockers an instructor certification includes. */
    private const int INSTRUCTOR_UNITS = 1;

    /** The item a role includes, and the one a certification includes, by their keys in the set's words. */
    private const array ITEMS = ['role' => 'totes', 'certification' => 'lockers'];

    /**
     * @param  Items  $items  The items, and their included units.
     * @param  IncludedUnits  $included  The rows an item has, and whether a role or a certification may have one yet.
     * @param  RoleService  $roles  Finds or makes the role.
     * @param  RoleGrantService  $grants  Gives it.
     * @param  Courses  $courses  The course whose instructor certification includes a locker.
     * @param  HeldCertifications  $certifications  That certification's id.
     */
    public function __construct(
        private Items $items,
        private IncludedUnits $included,
        private RoleService $roles,
        private RoleGrantService $grants,
        private Courses $courses,
        private HeldCertifications $certifications,
    ) {}

    /**
     * Make the role and its holding, and each row, where they are not there.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records were made.
     */
    public function made(SampleContext $context): int
    {
        if (! $this->included->isThere() || ! $this->included->takesRolesAndCertifications()) {
            return 0;
        }
        $named = [];
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->items->page($page, false)) as $item) {
            // Of the items of one name, as a site loaded before or made by hand may hold, the first with numbered units.
            if ($item->numbered && ! isset($named[$item->name])) {
                $named[$item->name] = $item;
            }
        }
        $made = 0;
        $totes = $named[SampleSetWords::ITEMS[self::ITEMS['role']][0]] ?? null;
        if ($totes instanceof Item && ! $this->has($totes, IncludedUnitType::Role)) {
            [$role, $roleMade] = $this->steward($context);
            $made += $roleMade + $this->added($totes, new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, self::STEWARD_UNITS));
        }
        $lockers = $named[SampleSetWords::ITEMS[self::ITEMS['certification']][0]] ?? null;
        $certificationId = $this->instructorCertification($context);
        if ($lockers instanceof Item && $certificationId !== null && ! $this->has($lockers, IncludedUnitType::Certification)) {
            $made += $this->added($lockers, new IncludedUnitInput(IncludedUnitType::Certification, $certificationId, self::INSTRUCTOR_UNITS));
        }

        return $made;
    }

    /**
     * Whether an item has a row of a type already.
     *
     * @param  Item  $item  The item.
     * @param  IncludedUnitType  $type  The type.
     */
    private function has(Item $item, IncludedUnitType $type): bool
    {
        return array_filter($this->included->rowsOf([$item])[$item->id] ?? [], static fn (IncludedWith $with): bool => $with->type === $type) !== [];
    }

    /**
     * Give an item one more row, its others kept, through the items part as an admin sets them.
     *
     * @param  Item  $item  The item.
     * @param  IncludedUnitInput  $row  The row.
     * @return int One.
     */
    private function added(Item $item, IncludedUnitInput $row): int
    {
        $rows = [];
        foreach ($this->included->rowsOf([$item])[$item->id] ?? [] as $with) {
            $rows[] = new IncludedUnitInput($with->type, $with->record->public_id, $with->row->units);
        }
        $rows[] = $row;
        self::accepted($this->items->change($item, new ItemChange(includedUnits: $rows)));

        return 1;
    }

    /**
     * The Shop steward role, found by its name or made, given to its sample member for the wood shop where
     * the member is there and does not hold it yet.
     *
     * @param  SampleContext  $context  The load.
     * @return array{0: Role, 1: int} The role, and how many records were made.
     */
    private function steward(SampleContext $context): array
    {
        $role = null;
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->roles->page($page)) as $found) {
            if ($found->name === self::STEWARD_ROLE && $found->retired_at === null) {
                $role = $found;
            }
        }
        $made = 0;
        if (! $role instanceof Role) {
            $levels = [];
            foreach (Area::cases() as $area) {
                $levels[$area->value] = $area === Area::Certifications ? Level::Manage : Level::None;
            }
            $role = $this->roles->create(new RoleDefinition(self::STEWARD_ROLE, new AreaLevels($levels), []));
            $made++;
        }
        $member = $context->people[self::STEWARD] ?? null;
        $shop = $context->areas[self::STEWARD_AREA] ?? null;
        if ($member !== null && $shop !== null) {
            $given = self::accepted($this->grants->give($member, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $shop->id)));
            $made += $given->wasRecentlyCreated ? 1 : 0;
        }

        return [$role, $made];
    }

    /**
     * The public id of the instructor certification of the first sample course that has one; null where
     * none has one yet.
     *
     * @param  SampleContext  $context  The load.
     */
    private function instructorCertification(SampleContext $context): ?string
    {
        foreach ($context->courses as $facts) {
            $key = $this->courses->record($facts->id)?->instructor_certification_id;
            $certification = $key === null ? null : ($this->certifications->byKeys([$key])[$key] ?? null);
            if ($certification !== null && $certification->retired_at === null) {
                return $certification->public_id;
            }
        }

        return null;
    }

    /**
     * An answer that is no refusal.
     *
     * @template T
     *
     * @param  T|Refusal  $answer  The answer.
     * @return T
     *
     * @throws \LogicException When it is a refusal, which a sample never is.
     */
    private static function accepted(mixed $answer): mixed
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
