<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The sizes the installed portal's icon is made in from the organization's logo (docs/design.md POR-2), as
 * the last part of the icon's address names them: a 192 and a 512 for the manifest, a 512 whose logo stands
 * inside the safe zone of a launcher that masks its icons, and a 180 that every page's head names for iOS,
 * which reads no icon of the manifest.
 */
enum PortalIconSize: string
{
    case Small = '192';
    case Large = '512';
    case Maskable = '512-maskable';
    case Touch = '180';

    /**
     * The side of the square icon, in pixels.
     *
     * @return positive-int
     */
    public function side(): int
    {
        return match ($this) {
            self::Small => 192,
            self::Large, self::Maskable => 512,
            self::Touch => 180,
        };
    }

    /**
     * The side of the centred square the logo is fitted inside, as a share of the icon's side. A maskable
     * icon's launcher may cut it to a circle of 80 percent of its side, and the square inscribed in that
     * circle is 56 percent of it; the others keep a margin of 8 percent all round.
     */
    public function logoShare(): float
    {
        return $this === self::Maskable ? 0.56 : 0.84;
    }
}
