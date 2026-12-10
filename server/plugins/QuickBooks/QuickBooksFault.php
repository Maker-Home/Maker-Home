<?php

declare(strict_types=1);

namespace Plugins\QuickBooks;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A refusal QuickBooks Online answered (docs/design.md QBO-5, QBO-6): its first error's code, message and
 * detail, and the element it names, read from `Fault.Error[0]`, with the status and Intuit's own id of the
 * request (`intuit_tid`), which the log keeps. The codes it is read by are QuickBooks' documented error codes
 * (docs/design.md section 21, to confirm in the sandbox: SANDBOX_CHECKS.md): 610 an object deleted, 2500 a
 * reference to a list entry no longer there, 5010 a stale sync token, 6240 a name already in use, 3200 and 401
 * a connection refused, 429 and 3001 too many calls.
 */
final readonly class QuickBooksFault
{
    /** An object deleted in QuickBooks. */
    public const string DELETED = '610';

    /** A reference to an account, item, customer or vendor QuickBooks no longer holds. */
    public const string STALE = '2500';

    /** An object changed since it was read. */
    public const string STALE_SYNC_TOKEN = '5010';

    /** A name already used by another customer, vendor or employee. */
    public const string DUPLICATE_NAME = '6240';

    /** What the developer's message of a refusal for a refused connection begins with, so the plugin marks the connection refused. */
    public const string CONNECTION_REFUSED = 'QuickBooks refused the connection';

    /** A request id already used (QBO-10), which QuickBooks answers for a second request that differs. */
    public const string DUPLICATE_REQUEST = '600';

    /**
     * @param  int  $status  The HTTP status.
     * @param  string  $code  The error's code, as QuickBooks gives it.
     * @param  string  $message  Its message.
     * @param  string  $detail  Its detail.
     * @param  ?string  $element  The element it names, where it names one.
     * @param  ?string  $intuitTid  Intuit's id of the request.
     */
    public function __construct(
        public int $status,
        public string $code,
        public string $message,
        public string $detail,
        public ?string $element = null,
        public ?string $intuitTid = null,
    ) {}

    /**
     * A fault from an answer's body; a plain one where the body holds none.
     *
     * @param  int  $status  The HTTP status.
     * @param  array<array-key, mixed>  $body  The decoded body.
     * @param  ?string  $intuitTid  Intuit's id of the request.
     */
    public static function of(int $status, array $body, ?string $intuitTid): self
    {
        $fault = $body['Fault'] ?? $body['fault'] ?? null;
        $errors = is_array($fault) ? ($fault['Error'] ?? $fault['error'] ?? null) : null;
        $first = is_array($errors) && isset($errors[0]) && is_array($errors[0]) ? $errors[0] : [];
        $text = static fn (mixed $value): string => is_scalar($value) ? mb_substr((string) $value, 0, 500) : '';

        return new self($status, $text($first['code'] ?? $status), $text($first['Message'] ?? $first['message'] ?? 'QuickBooks answered with status '.$status.'.'), $text($first['Detail'] ?? $first['detail'] ?? ''), ($first['element'] ?? null) === null ? null : $text($first['element']), $intuitTid);
    }

    /**
     * Whether it says the object asked about is deleted.
     */
    public function deleted(): bool
    {
        return $this->code === self::DELETED;
    }

    /**
     * Whether it says a reference names a list entry QuickBooks no longer holds.
     */
    public function stale(): bool
    {
        return $this->code === self::STALE;
    }

    /**
     * Whether it says the connection was refused: connect again.
     */
    public function connectionRefused(): bool
    {
        return $this->status === 401 || $this->code === '3200' || $this->code === '3100';
    }

    /**
     * Whether it says too many calls were made: try again later.
     */
    public function throttled(): bool
    {
        return $this->status === 429 || $this->code === '3001';
    }

    /**
     * QuickBooks' own words, for the posting's last fault: its message, and its detail where it adds one.
     */
    public function words(): string
    {
        return $this->detail === '' || $this->detail === $this->message ? $this->message : $this->message.': '.$this->detail;
    }

    /**
     * The refusal the core is answered (QBO-5): a person must mend a reference gone, a name in use, a
     * connection refused or anything QuickBooks validated; one that may pass later is tried again.
     */
    public function refusal(): Refusal
    {
        if ($this->connectionRefused()) {
            // Not a person's to mend at the posting: the connection is marked refused, nothing is tried until
            // the plugin is connected again, and then the posting is tried again.
            return new Refusal(RefusalCode::Unavailable, 'QuickBooks refused the connection. Connect again on the plugin\'s page; what waits is posted once it is. ('.$this->words().')', self::CONNECTION_REFUSED.': fault '.$this->code.', status '.$this->status.'.');
        }
        $code = match (true) {
            $this->throttled(), $this->status >= 500, $this->status === 0 => RefusalCode::Unavailable,
            $this->deleted() => RefusalCode::GoneThere,
            default => RefusalCode::NeedsPerson,
        };

        return new Refusal($code, $this->words(), 'QuickBooks answered fault '.$this->code.' with status '.$this->status.'.');
    }
}
