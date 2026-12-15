<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The approved sketches the kit draws whole, each a page of the component page's own
 * (/components/sketches/{sketch}, App\Http\Controllers\Kit\ShowSketch): the visitor's home, the
 * session's panel as a visitor sees it, the panel as a signed-in member sees it, the member's home with
 * the badge button and the badge tile, and the badge page. Each is drawn from the kit's parts with
 * placeholder words, so the look can be held to the sketch's pictures before a screen is built on the
 * parts.
 */
enum KitSketch: string
{
    case VisitorHome = 'visitorHome';
    case VisitorPanel = 'visitorPanel';
    case MemberPanel = 'memberPanel';
    case MemberHome = 'memberHome';
    case Badge = 'badge';

    /**
     * The page's title, before the organization's name.
     */
    public function title(): string
    {
        return match ($this) {
            self::VisitorHome => 'The visitor\'s home',
            self::VisitorPanel => 'Sample class',
            self::MemberPanel => 'Another sample class',
            self::MemberHome => 'Home',
            self::Badge => 'Badge',
        };
    }

    /**
     * Whether the page is drawn as a signed-in member sees it, with the account menu in the header.
     */
    public function asMember(): bool
    {
        return $this === self::MemberPanel || $this === self::MemberHome;
    }

    /**
     * The area the page is drawn in: the member's home in the member's, the panels and the visitor's
     * home in the public one. The badge page is drawn by its own layout, which sets its area itself.
     */
    public function area(): PageArea
    {
        return $this === self::MemberHome ? PageArea::Member : PageArea::Public;
    }
}
