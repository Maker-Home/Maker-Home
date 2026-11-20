<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Permissions\HoldingType;

/**
 * One holding through which a person holds permissions (docs/design.md PRM-4, PRM-8): its type, a role
 * given or a certification held, and its row key. A use of a permission stamps the holdings that gave it
 * by these.
 */
final readonly class HoldingRef
{
    /**
     * @param  HoldingType  $type  Its type.
     * @param  int  $key  Its row key, in the table of its type.
     */
    public function __construct(
        public HoldingType $type,
        public int $key,
    ) {}

    /**
     * A holding of a role.
     *
     * @param  int  $grantKey  The row key of the role given.
     */
    public static function roleGrant(int $grantKey): self
    {
        return new self(HoldingType::RoleGrant, $grantKey);
    }

    /**
     * A holding of a certification.
     *
     * @param  int  $holdingKey  The row key of the certification holding.
     */
    public static function certificationHolding(int $holdingKey): self
    {
        return new self(HoldingType::CertificationHolding, $holdingKey);
    }

    /**
     * The reference as one string, the same for two references exactly when they name the same holding.
     */
    public function id(): string
    {
        return $this->type->value.':'.$this->key;
    }

    /**
     * Some references with each one once, in the order first met.
     *
     * @param  list<self>  $refs  The references.
     * @return list<self>
     */
    public static function distinct(array $refs): array
    {
        $kept = [];
        foreach ($refs as $ref) {
            $kept[$ref->id()] ??= $ref;
        }

        return array_values($kept);
    }
}
