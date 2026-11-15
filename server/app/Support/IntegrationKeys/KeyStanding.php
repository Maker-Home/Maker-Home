<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Services\IntegrationKeys\StoredKeyVerifier;
use App\Support\Permissions\PersonHoldings;

/**
 * Where a key stands at one moment (docs/design.md PRM-8, PRM-12, R71, R239): whether it is accepted,
 * what it holds, and whether it has outlived its maker, each derived when asked and none stored. This is
 * the one place those are decided, from the key's state, its kind, what it was given and what its maker's
 * roles give now; the key's answer, the list's filter, the report of who may do what and the check at
 * each call read the answer {@see of()} gives.
 *
 * A key that can no longer be used, revoked or past its end, holds nothing and has outlived nobody. A
 * working key of fixed shape, the frontend's, holds its shape, the mark of a first-party frontend
 * included where it was given it, so that nobody is locked out of signing in when the admin who made it
 * leaves; a working general key holds what it was given that its maker's roles still give, and nothing
 * while its maker is gone or suspended. A working key of either kind has outlived its maker where the
 * maker is gone, suspended, or no longer holds by their roles every permission the key was given, the
 * mark among them: a first-party frontend's key that has is reported when it next calls
 * ({@see StoredKeyVerifier}). A working hardware's key holds what its hardware's kind gives a key and no
 * other, of what it was given, whoever set it up, and has outlived nobody: the hardware is the
 * organization's, and is cut off on its own page (D38, R586).
 *
 * A maker gives a permission by a holding with no limit of a role that gives it, never by a limited one
 * (PRM-5). A frontend's key, whose two permissions only state callers' addresses and pass on sign-ins,
 * is also given its shape by a maker who holds global admin with no limit, whatever their role's other
 * permissions: such a maker may be named as a frontend key's maker at the server's own command line,
 * where the operator is the root of trust ({@see makerGives()}).
 */
final readonly class KeyStanding
{
    /**
     * @param  IntegrationKeyState  $state  Whether it is accepted now.
     * @param  list<Permission>  $held  What it holds now; none where it is not working.
     * @param  bool  $outlivesMaker  Whether it is working and its maker is gone, suspended, or no longer
     *                               holds every permission it was given.
     */
    public function __construct(
        public IntegrationKeyState $state,
        public array $held,
        public bool $outlivesMaker,
    ) {}

    /**
     * Decide where a key stands.
     *
     * @param  IntegrationKeyState  $state  Whether it is accepted now.
     * @param  IntegrationKeyKind  $kind  Its kind, from what it was given.
     * @param  list<Permission>  $given  What it was given.
     * @param  ?PersonHoldings  $maker  What its maker's roles give now; null where the maker is gone or
     *                                  suspended.
     * @param  list<Permission>  $hardwareShape  For a hardware's key, what its hardware's kind gives a key.
     */
    public static function of(IntegrationKeyState $state, IntegrationKeyKind $kind, array $given, ?PersonHoldings $maker, array $hardwareShape = []): self
    {
        if ($state !== IntegrationKeyState::Working) {
            return new self($state, [], false);
        }
        if ($kind === IntegrationKeyKind::Hardware) {
            return new self($state, array_values(array_filter($given, static fn (Permission $permission): bool => in_array($permission, $hardwareShape, true))), false);
        }
        $makerGives = $maker === null ? [] : array_values(array_filter($given, static fn (Permission $permission): bool => self::makerGives($maker, $kind, $permission)));

        return new self(
            $state,
            $kind === IntegrationKeyKind::General ? $makerGives : $given,
            $maker === null || count($makerGives) !== count($given),
        );
    }

    /**
     * Whether what a maker's roles give now gives a key of a kind a permission: by a holding with no
     * limit of a role that gives it, or, for a frontend's key, by holding global admin with no limit.
     *
     * @param  PersonHoldings  $maker  What the maker's roles give now.
     * @param  IntegrationKeyKind  $kind  The key's kind.
     * @param  Permission  $permission  One of the permissions it was given.
     */
    public static function makerGives(PersonHoldings $maker, IntegrationKeyKind $kind, Permission $permission): bool
    {
        return $maker->gives($permission) || ($kind === IntegrationKeyKind::Frontend && $maker->gives(Permission::SystemGlobalAdmin));
    }
}
