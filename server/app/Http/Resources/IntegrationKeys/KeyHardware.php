<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\HardwareType;
use App\Models\Hardware\Hardware;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The piece of hardware an integration key is tied to, as the key's answer names it (HW-3,
 * API-22): its id, its name and its type.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Front door reader', 'type' => 'reader'])]
final readonly class KeyHardware
{
    /**
     * @param  PublicId  $id  The piece's id.
     * @param  string  $name  What it is called.
     * @param  HardwareType  $type  Its type, a key of x-catalogues.hardwareTypes.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public HardwareType $type,
    ) {}

    /**
     * The answer for a piece.
     *
     * @param  Hardware  $hardware  The piece, saved.
     *
     * @throws \LogicException When its type is not in the catalogue.
     */
    public static function of(Hardware $hardware): self
    {
        return new self($hardware->publicId(), $hardware->name, $hardware->typeOf());
    }
}
