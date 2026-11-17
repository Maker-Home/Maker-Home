<?php

declare(strict_types=1);

namespace App\Http\Resources\Channels;

use App\Support\PublicId;

/**
 * The plan or role the set of an automatic channel names, by its id and its name (docs/design.md SLK-4).
 */
final readonly class ChannelPeopleSetRecord
{
    /**
     * @param  PublicId  $id  The plan's or role's id.
     * @param  string  $name  Its name now.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}
}
