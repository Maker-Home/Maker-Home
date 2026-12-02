<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Services\IntegrationKeys\StoredKeyVerifier;
use App\Support\Permissions\PersonHoldings;

/**
 * Where a key stands at one moment (docs/design.md PRM-8, PRM-12, API-22, HW-3, R71, R239): whether it is
 * accepted, what it holds, and whether it has outlived its maker, each derived when asked and none
 * stored. This is the one place those are decided, from the key's state, its type, what it was given,
 * the hardware it is tied to and, for the mark alone, what its maker's roles and certifications give now;
 * the key's answer, the list's filter, the report of who may do what and the check at each call read the
 * answer {@see of()} gives.
 *
 * A key that can no longer be used, revoked or past its end, holds nothing and has outlived nobody. A
 * working key holds what it was given, whatever becomes of its maker: leaving, being suspended, losing a
 * role or a certification that stops counting changes nothing it may do (PRM-12). A frontend's key holds
 * its shape, the mark of a first-party frontend included where it was given it. A working key has
 * outlived its maker where the maker is gone, suspended, or no longer holds by their roles or
 * certifications every permission the key was given, the mark among them. That is a fact for a system
 * admin to act on, by replacing or revoking the key, and never limits the key: it is listed, and a
 * first-party frontend's key that has is reported when it next calls ({@see StoredKeyVerifier}). Revoking
 * is what stops a key.
 *
 * A working key tied to hardware, a device's key, is narrowed by data read from its hardware at each call,
 * which takes away and never gives (HW-3): where its hardware's type states its layouts, it holds, of
 * what it was given, only the type's own permissions and those of the layout set on its record
 * ({@see HardwareType::shapeShowing()}, HW-9). Nothing else narrows it here: where its type points at an
 * event, the permission function holds what an instructor of a class holds over it to that event, and the access check answers only about where
 * its hardware is located.
 *
 * A maker holds a permission by a holding with no limit of a role that gives it, or a certification that
 * counts and gives it everywhere, never by a limited one (PRM-5, PRM-12). A frontend's key, whose two
 * permissions only state callers' addresses and pass on sign-ins, is also given its shape by a maker who
 * holds global admin with no limit, whatever their role's other permissions: such a maker may be named as
 * a frontend key's maker at the server's own command line, where the operator is the root of trust
 * ({@see makerGives()}).
 */
final readonly class KeyStanding
{
    /**
     * @param  IntegrationKeyState  $state  Whether it is accepted now.
     * @param  list<Permission>  $held  What it holds now; none where it is not working.
     * @param  bool  $outlivesMaker  Whether it is working and its maker is gone, suspended, or no longer
     *                               holds every permission it was given.
     * @param  ?HardwareType  $hardwareType  For a key tied to hardware, the type of its hardware, which says
     *                                       where what it holds is held; null for any other key.
     */
    public function __construct(
        public IntegrationKeyState $state,
        public array $held,
        public bool $outlivesMaker,
        public ?HardwareType $hardwareType = null,
    ) {}

    /**
     * Decide where a key stands.
     *
     * @param  IntegrationKeyState  $state  Whether it is accepted now.
     * @param  IntegrationKeyType  $type  Its type, from what it was given.
     * @param  list<Permission>  $given  What it was given.
     * @param  ?PersonHoldings  $maker  What its maker's roles and certifications give now, read only for
     *                                  whether it has outlived them; null where the maker is gone or suspended.
     * @param  ?HardwareType  $hardwareType  For a key tied to hardware, its hardware's type; null for any
     *                                       other key.
     * @param  string  $layout  For a key tied to hardware, the layout set on its hardware's record; empty
     *                          for none, and for any other key.
     */
    public static function of(IntegrationKeyState $state, IntegrationKeyType $type, array $given, ?PersonHoldings $maker, ?HardwareType $hardwareType = null, string $layout = ''): self
    {
        if ($state !== IntegrationKeyState::Working) {
            return new self($state, [], false, $hardwareType);
        }
        $makerGives = $maker === null ? [] : array_values(array_filter($given, static fn (Permission $permission): bool => self::makerGives($maker, $type, $permission)));

        return new self($state, self::heldOf($state, $given, $hardwareType, $layout), $maker === null || count($makerGives) !== count($given), $hardwareType);
    }

    /**
     * What a key holds now, as {@see of()} decides it, without its maker, who never changes what a key holds:
     * nothing where it is not working; else what it was given, narrowed to its hardware type's shape and the
     * layout set on its record where the type states its layouts.
     *
     * @param  IntegrationKeyState  $state  Whether it is accepted now.
     * @param  list<Permission>  $given  What it was given.
     * @param  ?HardwareType  $hardwareType  For a key tied to hardware, its hardware's type; null for any other key.
     * @param  string  $layout  For a key tied to hardware, the layout set on its hardware's record; empty for none.
     * @return list<Permission>
     */
    public static function heldOf(IntegrationKeyState $state, array $given, ?HardwareType $hardwareType, string $layout): array
    {
        if ($state !== IntegrationKeyState::Working) {
            return [];
        }
        if ($hardwareType?->layouts() === null) {
            return $given;
        }
        $shown = $hardwareType->shapeShowing($layout);

        return array_values(array_filter($given, static fn (Permission $permission): bool => in_array($permission, $shown, true)));
    }

    /**
     * The permissions whose giving makes a key one that reads personal data (PRM-12, D127): each that reads
     * personal data; the global admin permission, since a key that holds it holds every permission a role
     * can give (PRM-3), those that read personal data among them; and the permission to export personal
     * data, which opens every path by which people's data leaves the server, such as a webhook subscription
     * that carries it (INT-8, REP-7), so a key that holds it carries an end as one that reads does.
     *
     * @return list<Permission>
     */
    public static function personalDataPermissions(): array
    {
        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->readsPersonalData()
            || in_array($permission, [Permission::SystemGlobalAdmin, Permission::ReportsReportRunExportPersonalData], true)));
    }

    /**
     * Whether a key given these permissions reads personal data: it was given one of
     * {@see personalDataPermissions()}.
     *
     * @param  list<Permission>  $given  What it was given.
     */
    public static function readsPersonalData(array $given): bool
    {
        return array_intersect(array_map(static fn (Permission $permission): string => $permission->value, $given), array_map(static fn (Permission $permission): string => $permission->value, self::personalDataPermissions())) !== [];
    }

    /**
     * Whether what a maker's roles and certifications give now gives a key of a type a permission: by a
     * holding with no limit of a role or a certification that gives it, or, for a frontend's key, by holding
     * global admin with no limit.
     *
     * @param  PersonHoldings  $maker  What the maker's roles and certifications give now.
     * @param  IntegrationKeyType  $type  The key's type.
     * @param  Permission  $permission  One of the permissions it was given.
     */
    public static function makerGives(PersonHoldings $maker, IntegrationKeyType $type, Permission $permission): bool
    {
        return $maker->gives($permission) || ($type === IntegrationKeyType::Frontend && $maker->gives(Permission::SystemGlobalAdmin));
    }
}
