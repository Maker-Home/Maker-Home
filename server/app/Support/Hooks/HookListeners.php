<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use Closure;

/**
 * Who listens for each hook (docs/design.md INT-7): each part registers its listeners in its own
 * service provider's `boot()`, and nowhere else.
 *
 *     $this->app->make(HookListeners::class)->listen(HookName::PersonCreated, WelcomeNewPerson::class);
 *
 * One per process, bound as a singleton. When a hook is fanned out, each listener registered for it gets
 * a job of its own. A listener is made when its job runs, by the maker the hooks part's service provider
 * gives, so it takes its collaborators by its constructor.
 */
final class HookListeners
{
    /** @var array<string, list<class-string<HookListener>>> A hook's name to its listeners, in the order registered. */
    private array $listeners = [];

    /**
     * @param  Closure(class-string<HookListener>): HookListener  $make  Makes a listener of a class.
     */
    public function __construct(private readonly Closure $make) {}

    /**
     * Register a listener for one hook.
     *
     * @param  HookName  $hook  The hook.
     * @param  class-string<HookListener>  $listener  The listener's class.
     *
     * @throws \LogicException When the class is registered for the hook already.
     */
    public function listen(HookName $hook, string $listener): void
    {
        if (in_array($listener, $this->listeners[$hook->value] ?? [], true)) {
            throw new \LogicException("{$listener} listens for {$hook->value} twice.");
        }
        $this->listeners[$hook->value][] = $listener;
    }

    /**
     * The listeners of one hook, in the order registered.
     *
     * @param  HookName  $hook  The hook.
     * @return list<class-string<HookListener>>
     */
    public function of(HookName $hook): array
    {
        return $this->listeners[$hook->value] ?? [];
    }

    /**
     * A listener of a class, made now.
     *
     * @param  class-string<HookListener>  $listener  The class.
     */
    public function make(string $listener): HookListener
    {
        return ($this->make)($listener);
    }
}
