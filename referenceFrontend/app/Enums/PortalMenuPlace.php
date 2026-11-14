<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where an entry of the member's menu stands: along the top bar by itself, in one of the bar's groups,
 * or in the account menu under the person's name (docs/design.md section 12). An entry says its place in
 * its own service provider, with one word, and nobody edits the layout to add one:
 *
 *     $menu->add((new PortalMenuEntry('Household', 'portal.household', 30))->in(PortalMenuPlace::Membership));
 *
 * A group is drawn only when it holds an entry the person is offered, and a group that holds one is
 * drawn as that entry alone, with no heading.
 */
enum PortalMenuPlace: string
{
    /** Along the top bar, by itself: the home and the calendar. */
    case Bar = 'bar';

    /** The bar's group of a person's membership: the membership, the account, the household. */
    case Membership = 'membership';

    /** The bar's group of what members share: the directory and the pages. */
    case Community = 'community';

    /** The account menu, under the person's name: their profile and their own settings. */
    case Account = 'account';

    /**
     * Whether the place is one of the bar's groups.
     */
    public function isGroup(): bool
    {
        return $this === self::Membership || $this === self::Community;
    }

    /**
     * The group's heading.
     *
     * @throws \LogicException For a place that is not a group, which has no heading.
     */
    public function heading(): string
    {
        return match ($this) {
            self::Membership => 'Membership',
            self::Community => 'Community',
            self::Bar, self::Account => throw new \LogicException('Only a group of the bar has a heading, not '.$this->value.'.'),
        };
    }

    /**
     * Where the group stands along the bar, among the entries' positions: the membership after the
     * calendar, what members share last.
     *
     * @throws \LogicException For a place that is not a group, whose entries stand by their own positions.
     */
    public function position(): int
    {
        return match ($this) {
            self::Membership => 30,
            self::Community => 60,
            self::Bar, self::Account => throw new \LogicException('Only a group of the bar stands at a position of its own, not '.$this->value.'.'),
        };
    }
}
