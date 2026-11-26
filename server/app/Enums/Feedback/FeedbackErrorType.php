<?php

declare(strict_types=1);

namespace App\Enums\Feedback;

/**
 * What an error a feedback report carries was (docs/design.md ADM-19), as the page that sent it said.
 */
enum FeedbackErrorType: string
{
    /** An exception nothing caught. */
    case Exception = 'exception';

    /** A promise rejected that nothing handled. */
    case Rejection = 'rejection';

    /** A script, a picture or a stylesheet that did not load. */
    case Resource = 'resource';

    /** An error the page wrote to the browser's console. */
    case ConsoleError = 'consoleError';

    /** A warning the page wrote to the browser's console. */
    case ConsoleWarning = 'consoleWarning';

    /** Any other the page named. */
    case Other = 'other';

    /**
     * The type of an error as the Feedback widget's protocol names it.
     *
     * @param  string  $sent  The name the page sent.
     */
    public static function fromSent(string $sent): self
    {
        return match ($sent) {
            'exception' => self::Exception,
            'rejection' => self::Rejection,
            'resource' => self::Resource,
            'console.error' => self::ConsoleError,
            'console.warn' => self::ConsoleWarning,
            default => self::Other,
        };
    }
}
