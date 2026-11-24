<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

use App\ApiClient\HoldingLimitType;
use Illuminate\Contracts\Support\Htmlable;

/**
 * What the permissions component (resources/views/components/permissions.blade.php) draws for one screen
 * (docs/design.md PRM-3): the grid, how the screen draws it, what is given, and for a form what the maker
 * may give. From those it says, for every single permission, cell, extra tick and row, whether it is
 * ticked, half-ticked or clear, whether it is drawn disabled and the few words it says, and each card's
 * count. Nothing is hidden for want of a permission: a tick a person can't use is drawn disabled with its
 * words. While All permissions is given every card reads All and every box is ticked.
 *
 * On a form, a single permission the maker does not hold, or that a certification's reach cannot carry,
 * is drawn disabled; where it is given all the same, a hidden field sends it as it was, so that saving the
 * form never takes away what the maker could not have given.
 */
final readonly class PermissionsShown
{
    /** A cell or a tick given in part. */
    public const string SOME = 'Some of these.';

    /** A tick the maker lacks everything under. */
    public const string LACKS = "Your roles don't give you this.";

    /** A tick the maker lacks some of what is under. */
    public const string LACKS_SOME = "Your roles don't give you all of this.";

    /** All permissions, on a certification. */
    public const string NOT_ON_A_CERTIFICATION = "A certification can't carry all permissions. Give it with a role.";

    /** All and None on a card while a search or Given only narrows it. */
    public const string NARROWED = 'Clear the search and Given only to use All';

    /** What a permission that reads a person's details says. */
    public const string PERSONAL_DATA = 'Personal data';

    /** The reach of a certification that gives its permissions everywhere: nothing is limited, and All permissions still can't be carried. */
    public const string EVERYWHERE = 'everywhere';

    /**
     * @param  PermissionGrid  $grid  The grid.
     * @param  PermissionsMode  $mode  How the screen draws it.
     * @param  array<string, true>  $given  What is given, by key: ticked on a form, held on a person's, given on a key's.
     * @param  bool  $allGiven  Whether All permissions is given.
     * @param  ?array<string, true>  $holds  What the maker holds, by key; null where they may give anything.
     * @param  ?string  $limitedTo  The type of record a certification's reach is limited to; null for anything else.
     * @param  array<string, true>  $unusable  What a key is given and can't use now, by key.
     * @param  array<string, string|Htmlable>  $aside  What the screen draws at the right of each single permission, by key.
     * @param  bool  $advanced  Whether the screen shows Advanced.
     * @param  string  $id  The id the component's own ids begin with.
     * @param  string  $name  The name a form sends the single permissions under, as a list.
     * @param  array<string, string>  $closed  Single permissions the screen draws disabled for a reason of its own, by key, each with its words.
     */
    private function __construct(
        public PermissionGrid $grid,
        public PermissionsMode $mode,
        private array $given,
        private bool $allGiven,
        private ?array $holds,
        private ?string $limitedTo,
        private array $unusable,
        private array $aside,
        public bool $advanced,
        public string $id,
        public string $name,
        private array $closed = [],
    ) {}

    /**
     * What one screen draws.
     *
     * @param  PermissionGrid  $grid  The grid.
     * @param  string  $id  The id the component's own ids begin with, one for each component on a page.
     * @param  PermissionsMode  $mode  How the screen draws it.
     * @param  list<string>  $given  What is given: ticked on a form, held on a person's, given on a key's.
     * @param  ?list<string>  $holds  What the maker holds; null where they may give anything.
     * @param  ?string  $limitedTo  The type of record a certification's reach is limited to (`area`, `course`), or {@see self::EVERYWHERE} for a certification that reaches everywhere; null for anything but a certification.
     * @param  list<string>  $unusable  What a key is given and can't use now.
     * @param  array<string, string|Htmlable>  $aside  What the screen draws at the right of each single permission, by key.
     * @param  bool  $advanced  Whether the screen shows Advanced.
     * @param  string  $name  The name a form sends the single permissions under, as a list.
     * @param  array<string, string>  $closed  Single permissions the screen draws disabled for a reason of its own, by key, each with its words: a new key's mark of a frontend where no app can be chosen.
     */
    public static function of(PermissionGrid $grid, string $id, PermissionsMode $mode = PermissionsMode::Form, array $given = [], ?array $holds = null, ?string $limitedTo = null, array $unusable = [], array $aside = [], bool $advanced = false, string $name = 'permissions', array $closed = []): self
    {
        $all = $grid->allPermissions();
        $flags = static fn (array $keys): array => array_fill_keys($keys, true);

        return new self($grid, $mode, $flags($given), $all !== null && in_array($all->key, $given, true), $holds === null ? null : $flags($holds), $limitedTo, $flags($unusable), $aside, $advanced, $id, $name, $closed);
    }

    /**
     * Whether All permissions is given, so that every card reads All.
     */
    public function allGiven(): bool
    {
        return $this->allGiven;
    }

    /**
     * Why All permissions can't be ticked on this form: on a certification, or where the maker lacks it;
     * null where it can.
     */
    public function allWithheld(): ?string
    {
        $all = $this->grid->allPermissions();

        return match (true) {
            $all === null || ! $this->mode->sets() => null,
            $this->limitedTo !== null => self::NOT_ON_A_CERTIFICATION,
            $this->holds !== null && ! isset($this->holds[$all->key]) => self::LACKS,
            default => null,
        };
    }

    /**
     * Whether a single permission is ticked: given, or under All permissions. A permission of "Also" is not
     * under All permissions (a mark of a frontend's key, which All permissions does not give), so it is
     * ticked where it is given itself, and stays a tick of its own while All permissions is ticked.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function ticked(SinglePermission $permission): bool
    {
        return $this->underAll($permission) || isset($this->given[$permission->key]);
    }

    /**
     * Whether All permissions is given and covers a single permission, so that it is drawn ticked and disabled.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function underAll(SinglePermission $permission): bool
    {
        if (! $this->allGiven) {
            return false;
        }
        foreach ($this->grid->cards() as $card) {
            foreach ($card->also as $also) {
                if ($also->key === $permission->key) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether a single permission was given itself, which a form puts back when All permissions is taken off.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function givenItself(SinglePermission $permission): bool
    {
        return isset($this->given[$permission->key]);
    }

    /**
     * Why a single permission can't be ticked on this form; null where it can. That the maker does not hold
     * it is said first, then that a certification can't carry it.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function withheld(SinglePermission $permission): ?string
    {
        if (! $this->mode->sets()) {
            return null;
        }
        if ($this->holds !== null && ! isset($this->holds[$permission->key])) {
            return self::LACKS;
        }
        if (isset($this->closed[$permission->key])) {
            return $this->closed[$permission->key];
        }
        if ($this->limitedTo !== null && $this->limitedTo !== self::EVERYWHERE && ! $permission->mayBeLimitedTo($this->limitedTo)) {
            return $this->unreachable();
        }

        return null;
    }

    /**
     * Whether a single permission is drawn disabled but given, and is one the maker lacks, so a hidden field
     * sends it as it was: a maker never takes away what they could not give. One a certification's reach
     * can't carry is not kept: it gives nothing within that reach, so it is not sent and not stored.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function carried(SinglePermission $permission): bool
    {
        return $this->withheld($permission) === self::LACKS && isset($this->given[$permission->key]);
    }

    /**
     * How much of a box is given.
     *
     * @param  GridBox  $box  The cell or the tick.
     */
    public function givenOf(GridBox $box): Given
    {
        return $this->allGiven && ! $box->isEmpty() ? Given::All : $this->grid->givenOf($box, $this->keys());
    }

    /**
     * How much of a row's four cells is given, which the tick before its name shows.
     *
     * @param  GridRow  $row  The row.
     */
    public function givenOfRow(GridRow $row): Given
    {
        return $this->allGiven ? Given::All : $this->grid->givenOfRow($row, $this->keys());
    }

    /**
     * Whether a box can't be ticked on this form: the maker lacks, or the reach can't carry, everything under it.
     *
     * @param  GridBox  $box  The cell or the tick.
     */
    public function boxWithheld(GridBox $box): bool
    {
        if (! $this->mode->sets() || $box->isEmpty()) {
            return false;
        }

        return array_filter($box->permissions, fn (SinglePermission $permission): bool => $this->withheld($permission) === null) === [];
    }

    /**
     * The few words a box says of itself: why it is disabled, why it gives only some of what is under it, or
     * that it is given in part; null where it says nothing.
     *
     * @param  GridBox  $box  The cell or the tick.
     */
    public function boxWords(GridBox $box): ?string
    {
        if ($box->isEmpty()) {
            return null;
        }
        $reasons = array_map(fn (SinglePermission $permission): ?string => $this->withheld($permission), $box->permissions);
        $lacks = in_array(self::LACKS, $reasons, true);
        $unreached = in_array($this->unreachable(), $reasons, true) && $this->limitedTo !== null;
        if ($this->boxWithheld($box)) {
            return $lacks ? self::LACKS : $this->unreachable();
        }

        return match (true) {
            $lacks => self::LACKS_SOME,
            $unreached => 'Some of these can\'t be limited to '.$this->limitNoun().'.',
            $this->givenOf($box) === Given::Some => self::SOME,
            default => null,
        };
    }

    /**
     * Whether a box holds something a key is given and can't use now, which its page draws in amber.
     *
     * @param  GridBox  $box  The cell or the tick.
     */
    public function unusable(GridBox $box): bool
    {
        return $this->mode === PermissionsMode::Key && ($this->allUnusable() || array_filter($box->keys(), fn (string $key): bool => isset($this->unusable[$key])) !== []);
    }

    /**
     * Whether a single permission is given to a key and can't be used now.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function unusableItself(SinglePermission $permission): bool
    {
        return $this->mode === PermissionsMode::Key && (isset($this->unusable[$permission->key]) || ($this->allUnusable() && $this->underAll($permission)));
    }

    /**
     * Whether a key is given All permissions and can't use it now, so that everything under it is drawn
     * in amber.
     */
    public function allUnusable(): bool
    {
        $all = $this->grid->allPermissions();

        return $this->mode === PermissionsMode::Key && $this->allGiven && $all !== null && isset($this->unusable[$all->key]);
    }

    /**
     * What a read-only mark says to a screen reader: given, in part, not, or given and not usable now; and
     * on the list of permissions, that it is there.
     *
     * @param  Given  $given  How much is given.
     * @param  bool  $unusable  Whether some of it is given and can't be used now.
     */
    public function markWords(Given $given, bool $unusable = false): string
    {
        return match (true) {
            $this->mode === PermissionsMode::Catalogue => 'A permission',
            $unusable => 'Given, not usable now',
            $given === Given::All => 'Given',
            $given === Given::Some => self::SOME,
            default => 'Not given',
        };
    }

    /**
     * The words of a cell with nothing under it: "No delete in Recurring items".
     *
     * @param  GridBox  $box  The cell.
     * @param  GridRow  $row  Its row.
     */
    public static function dashWords(GridBox $box, GridRow $row): string
    {
        return 'No '.strtolower($box->label).' in '.$row->title;
    }

    /**
     * A card's count: "65 of 71", or "All" while All permissions is given; on the list of permissions,
     * which gives nothing, how many it holds: "71 permissions".
     *
     * @param  GridCard  $card  The card.
     */
    public function countLine(GridCard $card): string
    {
        return match (true) {
            $this->mode === PermissionsMode::Catalogue => $card->total().' permissions',
            $this->allGiven => 'All',
            default => $this->grid->countLine($card, $this->keys()),
        };
    }

    /**
     * How many of a card's single permissions are given.
     *
     * @param  GridCard  $card  The card.
     */
    public function countOf(GridCard $card): int
    {
        return $this->allGiven ? $card->total() : $this->grid->countOf($card, $this->keys());
    }

    /**
     * What a single permission says of what a holding of it can be limited to: "Can be limited to an area
     * or a course"; null where it can't be.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public static function limitWords(SinglePermission $permission): ?string
    {
        $nouns = array_values(array_filter(array_map(self::noun(...), $permission->mayBeLimitedTo)));

        return $nouns === [] ? null : 'Can be limited to '.implode(' or ', $nouns);
    }

    /**
     * What the screen draws at the right of a single permission; null where it draws nothing.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function aside(SinglePermission $permission): string|Htmlable|null
    {
        return $this->aside[$permission->key] ?? null;
    }

    /**
     * The id of a box, unique on the page.
     *
     * @param  GridRow  $row  Its row.
     * @param  GridBox  $box  The box.
     */
    public function boxId(GridRow $row, GridBox $box): string
    {
        return $this->id.'-'.$row->name.'-'.($box->tick ? 'tick-' : '').$box->name;
    }

    /**
     * The id of a single permission's tick box, unique on the page.
     *
     * @param  SinglePermission  $permission  The permission.
     */
    public function singleId(SinglePermission $permission): string
    {
        return $this->id.'-'.str_replace('.', '-', $permission->key);
    }

    /**
     * The keys given, as a list.
     *
     * @return list<string>
     */
    private function keys(): array
    {
        return array_map(strval(...), array_keys($this->given));
    }

    /**
     * What a tick a certification's reach can't carry says: "Can't be limited to an area".
     */
    private function unreachable(): string
    {
        return "Can't be limited to ".$this->limitNoun();
    }

    /**
     * The type of record the reach is limited to, with its article: "an area", "a course".
     */
    private function limitNoun(): string
    {
        return self::noun($this->limitedTo ?? '') ?? 'a record';
    }

    /**
     * A type of record a holding can be limited to, with its article; null for one the client does not know.
     *
     * @param  string  $type  The type, as the catalogue names it.
     */
    private static function noun(string $type): ?string
    {
        return match (HoldingLimitType::tryFrom($type)) {
            HoldingLimitType::Area => 'an area',
            HoldingLimitType::Course => 'a course',
            HoldingLimitType::MailingList => 'a mailing list',
            null => null,
        };
    }
}
