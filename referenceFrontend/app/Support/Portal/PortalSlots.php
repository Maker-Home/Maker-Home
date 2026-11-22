<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * The places in the portal that later packages fill without editing a view of this one
 * (docs/design.md section 12, POR-6): the cards of the home page, those that stand first among them, and
 * the banners at the top of every portal page, where a payment problem is told until it is fixed (PAY-23).
 * A first card is one a person works from, as Utilities is: it stands above the calendar on a phone and
 * at the top of the side column on a wide screen, where the other cards stand below the calendar and
 * under the month. Each is a Blade view, added in the adding package's own service provider:
 *
 *     $this->callAfterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
 *         $slots->addCard('portal.registrations.card', 20);
 *     });
 *
 * A view is included with nothing passed to it; it asks for what it needs with `@inject` and draws
 * nothing when it has nothing for the person. One instance lives for the application.
 */
final class PortalSlots
{
    /** @var array<string, int> The home page's cards, each view by its position. */
    private array $cards = [];

    /** @var array<string, int> The home page's first cards, each view by its position. */
    private array $firstCards = [];

    /** @var array<string, int> The banners of every page, each view by its position. */
    private array $banners = [];

    /**
     * Add a card to the home page.
     *
     * @param  string  $view  The card's Blade view.
     * @param  int  $position  Where it stands: lower first, and cards at one position by view name.
     *
     * @throws \LogicException When the view is a card already.
     */
    public function addCard(string $view, int $position): void
    {
        if (isset($this->cards[$view]) || isset($this->firstCards[$view])) {
            throw new \LogicException("The portal card {$view} is added twice.");
        }
        $this->cards[$view] = $position;
    }

    /**
     * Add a card that stands first on the home page: above the calendar on a phone, and at the top of the
     * side column on a wide screen.
     *
     * @param  string  $view  The card's Blade view.
     * @param  int  $position  Where it stands among the first cards: lower first, and cards at one position by view name.
     *
     * @throws \LogicException When the view is a card already.
     */
    public function addFirstCard(string $view, int $position): void
    {
        if (isset($this->cards[$view]) || isset($this->firstCards[$view])) {
            throw new \LogicException("The portal card {$view} is added twice.");
        }
        $this->firstCards[$view] = $position;
    }

    /**
     * Add a banner to the top of every portal page.
     *
     * @param  string  $view  The banner's Blade view.
     * @param  int  $position  Where it stands: lower first, and banners at one position by view name.
     *
     * @throws \LogicException When the view is a banner already.
     */
    public function addBanner(string $view, int $position): void
    {
        if (isset($this->banners[$view])) {
            throw new \LogicException("The portal banner {$view} is added twice.");
        }
        $this->banners[$view] = $position;
    }

    /**
     * The home page's cards, in the order they are drawn.
     *
     * @return list<string>
     */
    public function cards(): array
    {
        return self::inOrder($this->cards);
    }

    /**
     * The home page's first cards, in the order they are drawn.
     *
     * @return list<string>
     */
    public function firstCards(): array
    {
        return self::inOrder($this->firstCards);
    }

    /**
     * The banners, in the order they are drawn.
     *
     * @return list<string>
     */
    public function banners(): array
    {
        return self::inOrder($this->banners);
    }

    /**
     * Views by position, then by name.
     *
     * @param  array<string, int>  $views  Each view by its position.
     * @return list<string>
     */
    private static function inOrder(array $views): array
    {
        $names = array_keys($views);
        usort($names, static fn (string $first, string $second): int => [$views[$first], $first] <=> [$views[$second], $second]);

        return $names;
    }
}
