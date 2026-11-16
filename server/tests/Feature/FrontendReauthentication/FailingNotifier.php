<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Contracts\Notifications\Notifier;
use App\Support\Notifications\NotificationTarget;

/**
 * A notifier that fails as it is handed a message, as a transport that breaks mid-call does, keeping the
 * link it was handed so a test can look for it where it must not be.
 */
final class FailingNotifier implements Notifier
{
    /** @var list<string> The links handed over, in order. */
    public array $links = [];

    /**
     * Keep the link and fail.
     *
     * @param  string  $key  The notice's key.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  What caused it.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function send(string $key, NotificationTarget $target, string $origin): void
    {
        $link = $target->secrets['link'] ?? null;
        if (is_string($link)) {
            $this->links[] = $link;
        }

        throw new \RuntimeException('The transport is broken.');
    }
}
