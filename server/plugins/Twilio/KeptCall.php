<?php

declare(strict_types=1);

namespace Plugins\Twilio;

/**
 * What is kept of a call Twilio posted (docs/design.md INT-9, LOG-3, MSG-9), as a form that processing
 * reads as it reads the whole call, and nothing more. Of a delivery state: `MessageSid`, `MessageStatus`,
 * `ErrorCode` and `To`. Of a message that says stop or asks for help: `MessageSid`, which of the two, as
 * `OptOutType`, and `From`, never its body, the sender's city, state, postcode or country, or any media
 * address. Of any other message, a START among them: `MessageSid` alone, which says it was such, never its
 * body or its number. Of a call that is neither, nothing. A reply's words are never kept.
 */
final readonly class KeptCall
{
    /**
     * What is kept of a call.
     *
     * @param  TwilioCall  $call  The call as it arrived, read.
     */
    public static function of(TwilioCall $call): string
    {
        $kept = match ($call->kind()) {
            TwilioCall::STATE => ['MessageSid' => $call->field('MessageSid'), 'MessageStatus' => $call->field('MessageStatus'), 'ErrorCode' => $call->field('ErrorCode'), 'To' => $call->field('To')],
            TwilioCall::MESSAGE => match ($call->reply()) {
                TwilioCall::STOP => ['MessageSid' => $call->field('MessageSid'), 'OptOutType' => 'STOP', 'From' => $call->field('From')],
                TwilioCall::HELP => ['MessageSid' => $call->field('MessageSid'), 'OptOutType' => 'HELP', 'From' => $call->field('From')],
                default => ['MessageSid' => $call->field('MessageSid')],
            },
            default => [],
        };
        $pairs = [];
        foreach ($kept as $name => $value) {
            if ($value !== null) {
                $pairs[] = urlencode($name).'='.urlencode($value);
            }
        }

        return implode('&', $pairs);
    }
}
