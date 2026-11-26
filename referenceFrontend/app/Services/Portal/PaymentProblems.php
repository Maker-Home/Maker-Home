<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\RecoveryCaseDetailList;
use App\ApiClient\RecoveryCaseStanding;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\PooledReader;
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
 *
 * The call is added to the request's pool by {@see ask()}, so the home sends it with its other reads;
 * it is bound for the request, so the banner reads the call that was asked.
 */
final class PaymentProblems implements PooledReader
{
    /** How many cases the banner names: one page, and a line that says there are more. */
    public const int SHOWN = 5;

    /** The standings of a case that is open, which the server keeps the list to. */
    public const array OPEN = [RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::WithAdmins];

    /** @var ?PendingCall<RecoveryCaseDetailList> The cases asked for; null until they are, or for nobody signed in. */
    private ?PendingCall $cases = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $current  Who the token in use belongs to.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $current,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * Ask for the person's open cases, once, for a person signed in.
     */
    #[\Override]
    public function ask(): void
    {
        $personId = $this->current->id();
        if ($personId !== null) {
            $this->cases ??= $this->pool->listPersonRecoveryCases($personId, limit: self::SHOWN, standing: self::standings());
        }
    }

    /**
     * The person's open cases, the first page of them.
     *
     * @return RecoveryCaseDetailList|null Null when nobody is signed in, the read was refused or could not
     *                                     be read, or no case is open.
     */
    public function open(): ?RecoveryCaseDetailList
    {
        $this->ask();
        if ($this->cases === null) {
            return null;
        }
        try {
            $cases = $this->cases->answer();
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
