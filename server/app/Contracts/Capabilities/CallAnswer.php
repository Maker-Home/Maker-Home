<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a receiver asks the door to answer a call it has proven with (docs/design.md INT-9, SEC-26): a
 * short body and its type, for an outside system that checks an address by what it answers, as a chat
 * product does when its address is saved. Most calls are answered with no body, and a receiver gives
 * this only for a call it proved, so a caller who proved nothing is never answered with a provider's
 * words.
 */
final readonly class CallAnswer
{
    /** The most bytes an answer's body has. */
    public const int MAX_BYTES = 4096;

    /** What a type may be: a media type, with a character set at most. */
    private const string TYPE = '/^[a-z]+\/[a-z0-9.+-]+(; ?charset=[A-Za-z0-9-]+)?$/';

    /**
     * @param  string  $body  The body, as it is to be sent.
     * @param  string  $contentType  Its type, such as `text/plain; charset=utf-8`.
     *
     * @throws ProviderNonsense When the body is past {@see MAX_BYTES} or the type is not a media type.
     */
    public function __construct(
        public string $body,
        public string $contentType,
    ) {
        if (strlen($body) > self::MAX_BYTES) {
            throw new ProviderNonsense('An answer to a call has at most '.self::MAX_BYTES.' bytes.');
        }
        if (preg_match(self::TYPE, $contentType) !== 1) {
            throw new ProviderNonsense('An answer to a call names its type as a media type.');
        }
    }
}
