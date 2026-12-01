<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Contracts\PooledReader;

/**
 * The places in the portal that later packages fill without editing a view of this one
 * (docs/design.md section 12, POR-6): the cards of the home page, those that stand first among them, and
 * the banners at the top of every portal page, where a payment problem is told until it is fixed (PAY-23).
 * A first card is one a person works from, as Utilities is: it stands above the calendar on a phone and
 * at the top of the side column on a wide screen, where the other cards stand below the calendar and
 * under the month. Each is a Blade view, added in the adding package's own service provider:
 *
 *     $this->callAfterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
 *         $slots->addCard('portal.registrations.card', 20, RegistrationsReader::class);
 *     });
 *
 * A view is included with nothing passed to it; it asks for what it needs with `@inject` and draws
 * nothing when it has nothing for the person. A view that reads the API names the reader it draws from
 * ({@see PooledReader}), bound for the request, and the home asks every reader named before anything is
 * drawn ({@see self::readers()}), so their reads go out together. One instance lives for the application.
 */
final class PortalSlots
{
    /** @var array<string, int> The home page's cards, each view by its position. */
    private array $cards = [];

    /** @var array<string, int> The home page's first cards, each view by its position. */
    private array $firstCards = [];

    /** @var array<string, int> The banners of every page, each view by its position. */
    private array $banners = [];

    /** @var array<string, class-string<PooledReader>> The reader each view that names one draws from, by view. */
    private array $readers = [];

    /**
     * Add a card to the home page.
     *
     * @param  string  $view  The card's Blade view.
     * @param  int  $position  Where it stands: lower first, and cards at one position by view name.
     * @param  ?class-string<PooledReader>  $reader  The reader it draws from; null for one that reads nothing.
     *
     * @throws \LogicException When the view is a card already.
     */
    public function addCard(string $view, int $position, ?string $reader = null): void
    {
        if (isset($this->cards[$view]) || isset($this->firstCards[$view])) {
            throw new \LogicException("The portal card {$view} is added twice.");
        }
        $this->cards[$view] = $position;
        $this->drawsFrom($view, $reader);
    }

    /**
     * Add a card that stands first on the home page: above the calendar on a phone, and at the top of the
     * side column on a wide screen.
     *
     * @param  string  $view  The card's Blade view.
     * @param  int  $position  Where it stands among the first cards: lower first, and cards at one position by view name.
     * @param  ?class-string<PooledReader>  $reader  The reader it draws from; null for one that reads nothing.
     *
     * @throws \LogicException When the view is a card already.
     */
    public function addFirstCard(string $view, int $position, ?string $reader = null): void
    {
        if (isset($this->cards[$view]) || isset($this->firstCards[$view])) {
            throw new \LogicException("The portal card {$view} is added twice.");
        }
        $this->firstCards[$view] = $position;
        $this->drawsFrom($view, $reader);
    }

    /**
     * Add a banner to the top of every portal page.
     *
     * @param  string  $view  The banner's Blade view.
     * @param  int  $position  Where it stands: lower first, and banners at one position by view name.
     * @param  ?class-string<PooledReader>  $reader  The reader it draws from; null for one that reads nothing.
     *
     * @throws \LogicException When the view is a banner already.
     */
    public function addBanner(string $view, int $position, ?string $reader = null): void
    {
        if (isset($this->banners[$view])) {
            throw new \LogicException("The portal banner {$view} is added twice.");
        }
        $this->banners[$view] = $position;
        $this->drawsFrom($view, $reader);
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
     * The readers the banners draw from, in the order the banners are drawn, each once: what every page of
     * the portal asks for its shell once it knows who is calling (App\Http\Middleware\AskShellReads).
     *
     * @return list<class-string<PooledReader>>
     */
    public function bannerReaders(): array
    {
        $readers = [];
        foreach ($this->banners() as $view) {
            $reader = $this->readers[$view] ?? null;
            if ($reader !== null && ! in_array($reader, $readers, true)) {
                $readers[] = $reader;
            }
        }

        return $readers;
    }

    /**
     * The readers the banners, the first cards and the cards draw from, in that order and each in the order
     * its views are drawn, each once: what the home asks before it draws anything.
     *
     * @return list<class-string<PooledReader>>
     */
    public function readers(): array
    {
        $readers = [];
        foreach ([...$this->banners(), ...$this->firstCards(), ...$this->cards()] as $view) {
            $reader = $this->readers[$view] ?? null;
            if ($reader !== null && ! in_array($reader, $readers, true)) {
                $readers[] = $reader;
            }
        }

        return $readers;
    }

    /**
     * Keep the reader a view draws from.
     *
     * @param  string  $view  The view.
     * @param  ?class-string<PooledReader>  $reader  The reader; null for none.
     *
     * @throws \LogicException When the reader is not a {@see PooledReader}.
     */
    private function drawsFrom(string $view, ?string $reader): void
    {
        if ($reader === null) {
            return;
        }
        if (! is_subclass_of($reader, PooledReader::class)) {
            throw new \LogicException("The reader of the portal view {$view} does not ask before it is read.");
        }
        $this->readers[$view] = $reader;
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
