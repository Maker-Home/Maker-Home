<?php

declare(strict_types=1);

namespace App\Console\Commands\Test;

use App\Support\IntegrationKeys\KeyText;
use App\Support\PublicId;

/**
 * What a browser stage's frontend is given to reach the server as itself (docs/design.md API-14, API-17):
 * its client id and secret and its integration key, new for each stage and of the shapes the server
 * gives out. The stage hands them to the frontend in its environment ({@see FrontendEnvironment}) and
 * registers them on the stage's server through the fixture address once it knows the frontend's port
 * ({@see StageCommand}), so a person can sign in through the stage's frontend and its calls are accepted.
 * The server makes the key a first-party frontend's, serving that client alone, so the stage's frontend
 * may sign people in on its own pages (API-13); the stage gives the frontend its own address, the origin
 * of its return address, as the one it states.
 */
final readonly class FrontendCredentials
{
    /** The fixture and method on the server's fixture address that register them. */
    public const string FIXTURE_PATH = '/stage/fixtures/frontend/registered';

    /**
     * @param  string  $clientId  The client id, a public id.
     * @param  string  $clientSecret  The client secret.
     * @param  string  $frontendKey  The integration key's text.
     */
    public function __construct(
        public string $clientId,
        #[\SensitiveParameter] public string $clientSecret,
        #[\SensitiveParameter] public string $frontendKey,
    ) {}

    /**
     * New credentials for one stage.
     */
    public static function fresh(): self
    {
        return new self(
            PublicId::fromBits(random_bytes(16))->value,
            bin2hex(random_bytes(32)),
            (new KeyText(self::base62(KeyText::SHORT_ID_LENGTH), self::base62(KeyText::SECRET_LENGTH)))->text(),
        );
    }

    /**
     * The body of the call to the fixture address that registers them, for a frontend whose sign-in
     * comes back to the address given.
     *
     * @param  string  $returnAddress  The frontend's return address, as the browser reaches it.
     * @return array{arguments: array{clientId: string, clientSecret: string, frontendKey: string, returnAddress: string}}
     */
    public function fixtureBody(string $returnAddress): array
    {
        return ['arguments' => [
            'clientId' => $this->clientId,
            'clientSecret' => $this->clientSecret,
            'frontendKey' => $this->frontendKey,
            'returnAddress' => $returnAddress,
        ]];
    }

    /**
     * Random base62 text.
     *
     * @param  int  $length  How many characters.
     */
    private static function base62(int $length): string
    {
        $alphabet = KeyText::alphabet();
        $text = '';
        for ($index = 0; $index < $length; $index++) {
            $text .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $text;
    }
}
