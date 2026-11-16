<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Http\Resources\Hardware\Hardware;
use App\Http\Resources\Shops\ShopSummary;
use App\Models\Areas\Area as AreaRecord;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\PublicId;

/**
 * An area, as the API gives it (docs/design.md ACC-29, ACC-12, R598): a room, a door or a zone that
 * access is controlled to. One shape for its read, a row of its list and every write to it.
 */
final readonly class AccessArea
{
    /**
     * @param  PublicId  $id  The area's id.
     * @param  string  $name  What the organization calls it, 1 to 100 characters.
     * @param  ?ShopSummary  $shop  The shop it belongs to; null for none, which makes it a system admin's.
     * @param  bool  $outsideDoor  Whether it is an outside door of the building, where a scan allowed puts a person in the building.
     * @param  bool  $inService  False while it is marked out of service, when every access check from hardware located at it is refused. Derived.
     * @param  ?string  $outOfServiceReason  The reason given with the mark, one line that whoever stands there reads; null while in service.
     * @param  ?\DateTimeInterface  $outOfServiceSince  When the mark was made; null while in service.
     * @param  ?list<Hardware>  $hardware  The hardware located at it, by name, at most eight pieces, each as its own read gives it. Given by the read alone, and left out for a caller who may not see hardware there (`access.hardware.view`).
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is not. A retired area takes no change.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?ShopSummary $shop,
        public bool $outsideDoor,
        public bool $inService,
        public ?string $outOfServiceReason,
        public ?\DateTimeInterface $outOfServiceSince,
        /** @var list<Hardware>|null The hardware located at it, by name, at most eight pieces, each as its own read gives it. Given by the read alone, and left out for a caller who may not see hardware there (`access.hardware.view`). */
        #[ReadAlone] #[MayBeLeftOut] public ?array $hardware,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for an area, its shop read already.
     *
     * @param  AreaRecord  $area  The area, saved.
     * @param  ?list<Hardware>  $hardware  The hardware located at it; null for a row, or a caller who may not see it.
     */
    public static function of(AreaRecord $area, ?array $hardware): self
    {
        return new self(
            $area->publicId(),
            $area->name,
            ShopSummary::of($area->shop),
            $area->outside_door,
            $area->inService(),
            $area->out_of_service_reason,
            $area->out_of_service_since,
            $hardware,
            $area->retired_at,
            $area->created_at,
            $area->updated_at,
        );
    }
}
