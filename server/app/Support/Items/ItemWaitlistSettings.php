<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the waitlists of extra items (docs/design.md SVC-10): how long a unit offered from a
 * waitlist is held for the person it is offered to.
 */
final readonly class ItemWaitlistSettings
{
    /** How many seconds a unit offered from a waitlist is held for the person it is offered to (SVC-10). */
    public const string OFFER_SECONDS = 'itemWaitlistOfferSeconds';

    /** The default: three days. */
    public const int DEFAULT_OFFER_SECONDS = 259_200;

    /** The fewest seconds an offer may last. */
    public const int LEAST_OFFER_SECONDS = 60;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::OFFER_SECONDS, SettingType::Integer, self::DEFAULT_OFFER_SECONDS),
        ];
    }
}
