<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Support\System\AlertHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;

/**
 * The log as a plugin is given it (docs/design.md SEC-25, INT-6): every line goes to the core's one log,
 * and nothing else of it is offered. Laravel's log manager, which the container gives for the log, has
 * public ways to the container (a driver it is extended with runs as the manager itself), so a plugin
 * that names the log in its manifest is handed this in its place.
 *
 * Each plugin is handed one of its own ({@see for()}), which names the plugin on every line it writes,
 * in the context field the alert reads ({@see AlertHandler::PLUGIN_LINE}): a plugin's message is its
 * own and may carry a value it was given, so an error of it is alerted by a constant text about the
 * plugin, and never by its message (SLK-9, R217).
 */
final readonly class PluginLog implements LoggerInterface
{
    use LoggerTrait;

    /**
     * @param  LoggerInterface  $log  The core's log.
     * @param  string  $plugin  The name of the plugin it is handed to; empty before it is handed to one.
     */
    public function __construct(private LoggerInterface $log, private string $plugin = '') {}

    /**
     * The log as one plugin is given it.
     *
     * @param  string  $plugin  The plugin's name.
     */
    public function for(string $plugin): self
    {
        return new self($this->log, $plugin);
    }

    /**
     * Write one line to the core's log, naming the plugin it is handed to.
     *
     * @param  string  $level  The level, as PSR-3 names it, such as `warning`.
     * @param  string|\Stringable  $message  The message.
     * @param  array<array-key, mixed>  $context  Its named context fields.
     */
    #[\Override]
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->log->log($level, $message, $this->plugin === '' ? $context : [...$context, AlertHandler::PLUGIN_LINE => $this->plugin]);
    }
}
