<?php

declare(strict_types=1);

namespace App\Support\Challenges;

/**
 * The answer to a challenge as a caller sends it (docs/design.md SEC-15): the challenge's id as the server
 * gave it, a full stop, then the response the challenge's page gave. The id the server gives is
 * the plugin's own id for the challenge in URL-safe base64 with no padding, which holds no full stop, so
 * the answer splits at its first and any id a plugin makes comes back as it was.
 */
final readonly class SentChallengeAnswer
{
    /** The most characters an answer as sent has. */
    public const int MAX_LENGTH = 4000;

    /**
     * @param  string  $challengeId  The plugin's own id for the challenge.
     * @param  string  $response  The response, as the page gave it.
     */
    private function __construct(
        public string $challengeId,
        public string $response,
    ) {}

    /**
     * The id the server gives a caller for one of the plugin's challenges.
     *
     * @param  string  $pluginChallengeId  The plugin's own id.
     */
    public static function idFor(string $pluginChallengeId): string
    {
        return rtrim(strtr(base64_encode($pluginChallengeId), '+/', '-_'), '=');
    }

    /**
     * An answer as it was sent.
     *
     * @param  string  $text  The answer.
     * @return ?self Null for text that is not an id the server could have given, a full stop and a response.
     */
    public static function read(string $text): ?self
    {
        $stop = strpos($text, '.');
        if ($stop === false || $stop === 0 || $stop === strlen($text) - 1) {
            return null;
        }
        $id = substr($text, 0, $stop);
        if (preg_match('/^[A-Za-z0-9_-]+$/', $id) !== 1) {
            return null;
        }
        $challengeId = base64_decode(strtr($id, '-_', '+/'), true);
        if ($challengeId === false || $challengeId === '' || self::idFor($challengeId) !== $id) {
            return null;
        }

        return new self($challengeId, substr($text, $stop + 1));
    }
}
