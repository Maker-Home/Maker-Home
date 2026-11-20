<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Psr\Log\LoggerInterface;

/**
 * Turns the API's refusal into what a page shows (docs/design.md API-3). The developer's message is
 * for whoever wrote the call, so it goes to the log, with the code, and never to a person. A refusal is
 * an expected answer, so it is logged at `info`. One is not: `ifMatchNeeded` says a form sent no version
 * of the record it was drawn from, which a form of the kit always sends (App\Support\Admin\RecordTags),
 * so it is a fault of the page, logged at `error`, and so is a form that arrives without the field.
 */
final readonly class RefusalsForPeople
{
    /** What the log says of a form sent without the version of the record it was drawn from. */
    public const string UNTAGGED = 'A form was sent without the version of the record it was drawn from';

    /**
     * @param  LoggerInterface  $log  Where the developer's message goes.
     */
    public function __construct(private LoggerInterface $log) {}

    /**
     * The refusal as a page may show it.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operation  The operation that was called, for the log.
     */
    public function forPerson(Refusal $refusal, string $operation): ShownRefusal
    {
        $context = ['operation' => $operation, 'code' => $refusal->error->code, 'devMessage' => $refusal->error->devMessage];
        if ($refusal->error->code === RefusalCode::IfMatchNeeded->value) {
            $this->log->error(self::UNTAGGED, $context);
        } else {
            $this->log->info('The API refused a call', $context);
        }

        return ShownRefusal::of($refusal);
    }

    /**
     * The refusal of a form that arrived without the version of the record it was drawn from, so that no
     * call was made: drawn as the API's `ifMatchNeeded`, in its words, and logged as a fault of the page.
     *
     * @param  string  $operation  The operation the form would have called, for the log.
     */
    public function untagged(string $operation): ShownRefusal
    {
        $this->log->error(self::UNTAGGED, ['operation' => $operation, 'code' => RefusalCode::IfMatchNeeded->value, 'field' => RecordTags::FIELD]);

        return new ShownRefusal(RefusalCode::IfMatchNeeded->value, RecordTags::NEEDED);
    }
}
