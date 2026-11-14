<?php

declare(strict_types=1);

namespace App\Support\System;

use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/**
 * Adds the alert to the configured log channel, beside its own destination and never in its place
 * (docs/design.md LOG-5, codingStandards Logging): the system part names this class among the channel's
 * taps in a web, worker or scheduler process and never in a test run, and Laravel calls it when it makes
 * the channel.
 */
final readonly class AttachAlert
{
    /**
     * @param  AlertHandler  $handler  The alert's destination.
     */
    public function __construct(private AlertHandler $handler) {}

    /**
     * Add the alert's destination to the channel.
     *
     * @param  Logger  $logger  The channel Laravel made.
     *
     * @throws \LogicException When the channel is not a Monolog logger, which every configured one is.
     */
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! $monolog instanceof Monolog) {
            throw new \LogicException('The configured log channel is a Monolog logger.');
        }
        $monolog->pushHandler($this->handler);
    }
}
