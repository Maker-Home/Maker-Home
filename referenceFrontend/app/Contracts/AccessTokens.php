<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * The signed-in person's token as the API transport needs it: current, renewed when due, and dropped
 * when the API no longer takes it.
 */
interface AccessTokens
{
    /**
     * The token to send, renewed first when it is due.
     *
     * @return ?string Null when nobody is signed in, or the renewal was refused and the sign-in ended.
     */
    public function current(): ?string;

    /**
     * The API answered a call made with the token as though no credential was sent: the sign-in session
     * has ended on the server's side (SEC-21), so it ends here too.
     */
    public function refused(): void;
}
