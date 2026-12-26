<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Contract\StringFormat;
use App\Enums\Permissions\UnmetNeedReason;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Permissions\UnmetNeed as Unmet;
use App\Support\PublicId;

/**
 * A certification a holding's role needs that does not count for its holder now (PRM-7,
 * PRM-8), so the holding gives nothing until it is renewed, unless its role carries the global admin
 * permission, which keeps working.
 */
#[Example(['certificationId' => 'Jx4pS9mC', 'name' => 'CNC router', 'since' => '2030-04-01', 'reason' => 'expired'])]
final readonly class UnmetNeed
{
    /**
     * @param  PublicId  $certificationId  The certification's id.
     * @param  string  $name  What the certification is called.
     * @param  ?string  $since  The day it stopped counting for the holder; null where they never held it, or it is deleted.
     * @param  UnmetNeedReason  $reason  Why it does not count: the holder's holding of it expired, lapsed or was revoked, they never held it, or the certification is deleted, whatever the holding.
     */
    public function __construct(
        public PublicId $certificationId,
        public string $name,
        #[Format(StringFormat::Date)] public ?string $since,
        public UnmetNeedReason $reason,
    ) {}

    /**
     * The answer for a need not met.
     *
     * @param  Unmet  $unmet  The need.
     */
    public static function of(Unmet $unmet): self
    {
        return new self($unmet->certification->publicId(), $unmet->certification->name, $unmet->since, $unmet->reason);
    }
}
