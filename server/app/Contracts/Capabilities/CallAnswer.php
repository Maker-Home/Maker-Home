<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\WebhookReceiverAbility;

/**
 * The short plain text the door answers a call with, when a receiver has proven it and asks for one
 * (docs/design.md INT-9, SEC-26, R103): for an outside system that checks an address by what it answers,
 * as a chat product does when its address is saved. Only a receiver that declares
 * {@see WebhookReceiverAbility::AnswersWithText} gives one, and only for a call it proved, so a caller who
 * proved nothing is never answered with a provider's words. It is sent as `text/plain`.
 */
final readonly class CallAnswer
{
    /** The most characters an answer has. */
    public const int MAX_LENGTH = 512;

    /** What an answer is: 1 to {@see MAX_LENGTH} printable ASCII characters. */
    public const string PATTERN = '^[\x20-\x7E]{1,'.self::MAX_LENGTH.'}$';

    /** The type it is sent as. */
    public const string CONTENT_TYPE = 'text/plain; charset=utf-8';

    /** The type it is sent as: always {@see CONTENT_TYPE}. */
    public string $contentType;

    /**
     * @param  string  $body  The text: 1 to {@see MAX_LENGTH} printable ASCII characters.
     *
     * @throws ProviderNonsense When the text is empty, too long, or holds a character that is not printable ASCII.
     */
    public function __construct(public string $body)
    {
        if (preg_match('/'.self::PATTERN.'/D', $body) !== 1) {
            throw new ProviderNonsense('An answer to a call is 1 to '.self::MAX_LENGTH.' printable ASCII characters.');
        }
        $this->contentType = self::CONTENT_TYPE;
    }
}
