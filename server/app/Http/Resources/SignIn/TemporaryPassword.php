<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Support\Contract\Example;
use App\Support\SignInPages\MadeTemporaryPassword;

/**
 * A temporary password just set for a person (SEC-69): the one answer that ever carries it.
 * The person signs in with it once, and is led straight to choosing a new password.
 */
#[Example(['password' => 'k7q2m9xdp4twz8hn', 'expiresAt' => '2030-06-04T18:30:00Z'])]
final readonly class TemporaryPassword
{
    /**
     * @param  string  $password  The password: lowercase letters and digits, none that look alike, 16 of them or the person's least length where that is longer. Shown this once and never again.
     * @param  \DateTimeInterface  $expiresAt  When it ends, the setting `temporaryPasswordDays` after it was set. After it, it is refused as a wrong password is.
     */
    public function __construct(
        #[\SensitiveParameter] public string $password,
        public \DateTimeInterface $expiresAt,
    ) {}

    /**
     * The answer for a temporary password just set.
     *
     * @param  MadeTemporaryPassword  $made  The password and when it ends.
     */
    public static function of(MadeTemporaryPassword $made): self
    {
        return new self($made->password, $made->until);
    }
}
