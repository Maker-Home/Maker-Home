<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\RecoveryCaseDetailList;
use App\ApiClient\RecoveryCaseStanding;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use Psr\Log\LoggerInterface;

/**
 * The signed-in person's payments that failed and are still due, for the banner at the top of every
 * portal page (docs/design.md PAY-23, POR-6): their cases of a failed payment that are open, as
 * `listPersonRecoveryCases` answers them to this person with the open standings, the newest first, the
 * first page of {@see self::SHOWN}. Which cases are open, what each owes and what it is for are the
 * server's answers; nothing is worked out here.
 *
 * It costs a page one call, made only for a person signed in, whose id the read of who is calling
 * already gives ({@see CurrentPerson}). It never stops a page: a refusal, or an answer the client cannot
 * read, is answered as nothing to show, and the second is told in the log.
 */
final readonly class PaymentProblems
{
    /** How many cases the banner names: one page, and a line that says there are more. */
    public const int SHOWN = 5;

    /** The standings of a case that is open, which the server keeps the list to. */
    public const array OPEN = [RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::WithAdmins];

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $current  Who the token in use belongs to.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $current,
        private LoggerInterface $log,
    ) {}

    /**
     * The person's open cases, the first page of them.
     *
     * @return RecoveryCaseDetailList|null Null when nobody is signed in, the read was refused or could not
     *                                     be read, or no case is open.
     */
    public function open(): ?RecoveryCaseDetailList
    {
        $personId = $this->current->id();
        if ($personId === null) {
            return null;
        }
        try {
            $cases = $this->api->listPersonRecoveryCases($personId, null, self::SHOWN, self::standings());
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s open payment cases could not be read', ['reason' => $failure->getMessage()]);

            return null;
        }

        return $cases instanceof Refusal || $cases->items === [] ? null : $cases;
    }

    /**
     * The open standings as the operation takes them: their values with a comma between.
     */
    public static function standings(): string
    {
        return implode(',', array_map(static fn (RecoveryCaseStanding $standing): string => $standing->value, self::OPEN));
    }
}
