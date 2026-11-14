<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Which of the three areas a page belongs to: the public pages, a member's own pages, or the admin
 * pages. The page shell marks the area on the body, so the stylesheet can place the menu (along the top,
 * or down the side for an admin) and know where a full page stops growing.
 */
enum PageArea: string
{
    case Public = 'public';
    case Member = 'member';
    case Admin = 'admin';

    /**
     * The class the body carries.
     */
    public function bodyClass(): string
    {
        return 'mh-area-'.$this->value;
    }

    /**
     * Whether the area's menu stands down the side of a wide screen, and not along the top.
     */
    public function menuDownTheSide(): bool
    {
        return $this === self::Admin;
    }
}
