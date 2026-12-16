<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Support\PublicId;

/**
 * The fingerprint of a fault or a security event (docs/design.md QUE-2, LOG-5, SEC-28): what repeats of
 * one problem share, so that the two task lists that count repeats show them as one task. The one place the
 * key of each type and the normalization are written, so the stored log, which keeps a line's fingerprint
 * beside it, and the task lists agree.
 *
 * The key is the problem, never the occurrence:
 *
 * - a logged error: the class of the failure the line carries, where it carries one, and its message with
 *   the variable parts taken out ({@see normal()});
 * - a scheduled job's run that failed, which is a logged line carrying the job in its `job` context: the
 *   scheduled job and the first line of its message, normalized;
 * - a failed queued job: the job's name and the first line of its failure, normalized, never the job's id;
 * - a webhook delivery that failed: the subscription and the status of its last answer;
 * - a plugin's fault: the plugin and the fault's type;
 * - a security event: its type, the limit's class and what it counts where it is a limit's, and its subject;
 * - anything shown one task each (a job held too long, a stale backup, a plugin that does not fit, a key's
 *   counts): its own reference.
 *
 * A fingerprint is the SHA-256 of the key in hexadecimal: 64 characters, the same on every machine, and
 * nothing a person reads.
 */
final class FaultFingerprints
{
    /** What a variable part of a message is replaced by. */
    public const string PLACEHOLDER = '#';

    /** The context field that names the job a line was logged in. */
    private const string JOB_FIELD = 'job';

    /** What a scheduled job's name begins with in that field. */
    private const string SCHEDULED_JOB = 'scheduledJob:';

    /**
     * The variable parts of a message, in the order they are taken out: an email address, a quoted word,
     * a UUID, one of the system's ids (letters and digits of its length, holding a digit), a long run of hexadecimal,
     * and any run of digits.
     *
     * @var list<string>
     */
    private const array VARIABLE = [
        '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
        '/"[^"\n]*"|\'[^\'\n]*\'|`[^`\n]*`/',
        '/\b[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\b/',
        '/\b(?=[0-9A-Za-z]*[0-9])[0-9A-Za-z]{'.PublicId::LENGTH.'}\b/',
        '/\b(?:0x)?[0-9a-fA-F]{8,}\b/',
        '/\d+/',
    ];

    /**
     * The fingerprint of a line of the stored log.
     *
     * @param  string  $message  The line's message.
     * @param  array<string, mixed>  $context  Its context as the stored log keeps it: a failure as an array with its `failure` class.
     */
    public static function ofLogLine(string $message, array $context): string
    {
        $job = $context[self::JOB_FIELD] ?? null;
        if (is_string($job) && str_starts_with($job, self::SCHEDULED_JOB)) {
            return self::of('scheduledJob', $job, self::normal(self::firstLine($message)));
        }

        return self::of('logEntry', self::failureClass($context), self::normal($message));
    }

    /**
     * The fingerprint of a queued job that failed for good.
     *
     * @param  string  $job  The job's name, as its payload gives it.
     * @param  string  $failure  Its failure, as Laravel keeps it.
     */
    public static function ofFailedJob(string $job, string $failure): string
    {
        return self::of('jobQueueItem', $job, self::normal(self::firstLine($failure)));
    }

    /**
     * The fingerprint of a webhook delivery that failed.
     *
     * @param  string  $subscriptionId  The subscription's id.
     * @param  ?int  $status  The status of its last answer; null where none came.
     */
    public static function ofDelivery(string $subscriptionId, ?int $status): string
    {
        return self::of('webhookDelivery', $subscriptionId, $status === null ? 'none' : (string) $status);
    }

    /**
     * The fingerprint of a plugin's fault.
     *
     * @param  string  $pluginId  The plugin's id.
     * @param  string  $type  The fault's type.
     */
    public static function ofPluginFault(string $pluginId, string $type): string
    {
        return self::of('pluginFault', $pluginId, $type);
    }

    /**
     * The fingerprint of the counts of a security event.
     *
     * @param  string  $type  The session's type.
     * @param  ?string  $rateLimitClass  The limit's class, for a limit.
     * @param  ?string  $countedBy  What the limit counts, for a limit.
     * @param  string  $subject  What the counts are against.
     */
    public static function ofSecurityEvent(string $type, ?string $rateLimitClass, ?string $countedBy, string $subject): string
    {
        return self::of('securityEvent', $type, $rateLimitClass ?? '', $countedBy ?? '', $subject);
    }

    /**
     * The fingerprint of a fault shown one task each: its own reference.
     *
     * @param  string  $type  What it is.
     * @param  string  $reference  What names it.
     */
    public static function ofOne(string $type, string $reference): string
    {
        return self::of('one', $type, $reference);
    }

    /**
     * A message with its variable parts taken out, each replaced by {@see PLACEHOLDER}, and its runs of
     * space made one, so two occurrences that differ only in an id, a number, a quoted word or an address
     * read the same.
     *
     * @param  string  $message  The message.
     */
    public static function normal(string $message): string
    {
        $normal = $message;
        foreach (self::VARIABLE as $pattern) {
            $normal = (string) preg_replace($pattern, self::PLACEHOLDER, $normal);
        }

        return trim((string) preg_replace('/\s+/', ' ', $normal));
    }

    /**
     * The first line of a text.
     *
     * @param  string  $text  The text.
     */
    public static function firstLine(string $text): string
    {
        return trim(explode("\n", str_replace("\r", '', $text), 2)[0]);
    }

    /**
     * The class of the failure a line's context carries: its `exception` first, then the first value that is
     * a failure; empty where it carries none.
     *
     * @param  array<string, mixed>  $context  The line's context.
     */
    private static function failureClass(array $context): string
    {
        $values = $context;
        if (isset($context['exception'])) {
            $values = ['exception' => $context['exception'], ...$context];
        }
        foreach ($values as $value) {
            if (is_array($value) && is_string($value['failure'] ?? null)) {
                return $value['failure'];
            }
        }

        return '';
    }

    /**
     * The fingerprint of a key's parts.
     *
     * @param  string  ...$parts  The parts, joined by a character none of them holds.
     */
    private static function of(string ...$parts): string
    {
        return hash('sha256', implode("\x1F", $parts));
    }
}
