<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendReauthentication;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A reauthentication given by pressing its emailed link (SEC-59): the reauthentication, which now counts
 * for the action it was asked for.
 */
#[Example(['reauthenticationId' => 'Qe6tH2vZ'])]
final readonly class AnsweredReauthentication
{
    /**
     * @param  PublicId  $reauthenticationId  The reauthentication given.
     */
    public function __construct(
        public PublicId $reauthenticationId,
    ) {}
}
