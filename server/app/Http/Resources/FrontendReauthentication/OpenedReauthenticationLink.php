<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendReauthentication;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A reauthentication's emailed link, opened in the browser signed in to the session that asked
 * (SEC-59, SEC-20): the reauthentication it gives and what is about to be done. Opening gives nothing; a press does.
 */
#[Example(['reauthenticationId' => 'Qe6tH2vZ', 'action' => 'Change the role grants of Sample Member.', 'records' => ['Sample Member']])]
final readonly class OpenedReauthenticationLink
{
    /**
     * @param  PublicId  $reauthenticationId  The reauthentication the link gives.
     * @param  string  $action  What is about to be done, as one sentence in the server's own words.
     * @param  list<string>  $records  The records it is for, each in its part's words or by its id; empty for an action on no one record.
     */
    public function __construct(
        public PublicId $reauthenticationId,
        public string $action,
        public array $records,
    ) {}
}
