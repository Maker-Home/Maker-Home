<?php

declare(strict_types=1);

namespace App\Support\Portal;

use Illuminate\Contracts\Container\Container;

/**
 * The screens of the roster types (docs/design.md EVT-1, POR-12): for each type's key, as a program stores
 * it and a session answers it (`rosterType`), the screen that draws a class's page for its instructor. Each
 * part adds its own in its service provider:
 *
 *     $this->callAfterResolving(RosterScreens::class, static function (RosterScreens $screens): void {
 *         $screens->add('onboarding', OnboardingRosterScreen::class);
 *     });
 *
 * A key with no screen, or a session that answers none, is drawn by the standard roster's. One instance
 * lives for the application, and each screen is made when a page asks for it.
 */
final class RosterScreens
{
    /** The key of the standard roster, which draws every type that has no screen. */
    public const string STANDARD = 'standard';

    /** @var array<string, class-string<RosterScreen>> Each screen, by its type's key. */
    private array $screens = [];

    /**
     * @param  Container  $container  What makes a screen when a page asks for it.
     */
    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * Add the screen of a roster type.
     *
     * @param  string  $key  The type's key.
     * @param  class-string<RosterScreen>  $screen  The screen.
     *
     * @throws \LogicException When the key has a screen already.
     */
    public function add(string $key, string $screen): void
    {
        if (isset($this->screens[$key])) {
            throw new \LogicException("The roster type {$key} has a screen already.");
        }
        $this->screens[$key] = $screen;
    }

    /**
     * The screen of a type: its own where it has one, and otherwise the standard roster's.
     *
     * @param  ?string  $key  The type's key, as the session answers it; null where it answers none.
     *
     * @throws \LogicException When the standard roster has no screen.
     */
    public function for(?string $key): RosterScreen
    {
        $screen = $this->screens[$key ?? self::STANDARD] ?? $this->screens[self::STANDARD] ?? null;
        if ($screen === null) {
            throw new \LogicException('The standard roster has no screen.');
        }
        $made = $this->container->make($screen);
        if (! $made instanceof RosterScreen) {
            throw new \LogicException("The screen {$screen} is not a roster screen.");
        }

        return $made;
    }
}
