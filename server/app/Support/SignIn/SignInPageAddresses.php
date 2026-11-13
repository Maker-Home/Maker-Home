<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * Where the server's sign-in pages are (docs/design.md API-13, R37): the server's own address, set at
 * install, and the paths of the pages under it.
 */
final readonly class SignInPageAddresses
{
    /** The sign-in page a browser that is not signed in is shown first. */
    public const string SIGN_IN_PATH = '/signIn';

    /** Where a fresh proof is given, followed by the proof's id. */
    public const string FRESH_PROOF_PATH = '/signIn/freshProof/';

    /**
     * @param  string  $serverAddress  The server's address, with its scheme and no trailing slash.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The page where one fresh proof is given.
     *
     * @param  string  $proofId  The proof's public id.
     */
    public function freshProof(string $proofId): string
    {
        return rtrim($this->serverAddress, '/').self::FRESH_PROOF_PATH.$proofId;
    }
}
