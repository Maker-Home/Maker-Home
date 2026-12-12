<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use App\Contracts\SignInPages\GuessHolds;

/**
 * Keeps every password guess held unchecked, in place of the security events (docs/design.md SEC-28).
 */
final class RecordingGuessHolds implements GuessHolds
{
    /** @var list<array{subject: string, endsAt: \DateTimeInterface}> Every guess held, in order. */
    public array $held = [];

    /**
     * Keep the guess held.
     *
     * @param  string  $subject  What it was held for.
     * @param  \DateTimeInterface  $endsAt  When the wait that held it ends.
     */
    #[\Override]
    public function hold(string $subject, \DateTimeInterface $endsAt): void
    {
        $this->held[] = ['subject' => $subject, 'endsAt' => $endsAt];
    }
}
