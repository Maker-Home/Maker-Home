<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\WebhookReceiverAbility;

/**
 * The short answer the door answers a call with, when a receiver has proven it and asks for one
 * (docs/design.md INT-9, SEC-26, R103): for an outside system that checks an address by what it answers,
 * as a chat product does when its address is saved, or that reads a short document in answer, as a text
 * service reads an empty one to send nothing back. Only a receiver that declares
 * {@see WebhookReceiverAbility::AnswersWithText} gives one, and only for a call it proved, so a caller who
 * proved nothing is never answered with a plugin's words. It is sent as one type from a fixed list:
 * plain text, which is the usual, or XML ({@see TYPES}).
 */
final readonly class CallAnswer
{
    /** The most characters an answer has. */
    public const int MAX_LENGTH = 512;

    /** What an answer is: 1 to {@see MAX_LENGTH} printable ASCII characters. */
    public const string PATTERN = '^[\x20-\x7E]{1,'.self::MAX_LENGTH.'}$';

    /** The type of plain text, the usual answer. */
    public const string CONTENT_TYPE = 'text/plain; charset=utf-8';

    /** The type of a short XML document. */
    public const string XML_TYPE = 'text/xml; charset=utf-8';

    /** The types an answer may be sent as. */
    public const array TYPES = [self::CONTENT_TYPE, self::XML_TYPE];

    /**
     * @param  string  $body  The answer: 1 to {@see MAX_LENGTH} printable ASCII characters.
     * @param  string  $contentType  The type it is sent as, one of {@see TYPES}.
     *
     * @throws PluginNonsense When the answer is empty, too long, or holds a character that is not
     *                        printable ASCII, or its type is not one of the list.
     */
    public function __construct(public string $body, public string $contentType = self::CONTENT_TYPE)
    {
        if (preg_match('/'.self::PATTERN.'/D', $body) !== 1) {
            throw new PluginNonsense('An answer to a call is 1 to '.self::MAX_LENGTH.' printable ASCII characters.');
        }
        if (! in_array($contentType, self::TYPES, true)) {
            throw new PluginNonsense('An answer to a call is sent as plain text or as XML.');
        }
    }
}
