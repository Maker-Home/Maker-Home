<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\OperatorDetails;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Support\Audit\Actor;
use App\Support\PublicId;
use Illuminate\Log\Context\Repository;

/**
 * Makes the actor of a write from the command line, the one place it is made (docs/design.md OPS-31,
 * AUD-1): the command line, for the person named, on the host and as the operating-system account the
 * command was run from, with the request id the command run was given.
 */
final readonly class CommandLineActors
{
    /**
     * @param  OperatorDetails  $operator  Where the command was run from.
     * @param  \Closure(): Repository  $context  Laravel's context as it stands now, which holds the command
     *                                           run's request id; the framework makes it again for each job.
     */
    public function __construct(
        private OperatorDetails $operator,
        private \Closure $context,
    ) {}

    /**
     * The command line acting for a person.
     *
     * @param  PublicId  $forPerson  The person the change is made for.
     */
    public function forPerson(PublicId $forPerson): Actor
    {
        $requestId = ($this->context)()->get(LogContextKey::RequestId->value);

        return new Actor(
            origin: ActorOrigin::CommandLine,
            type: ActorType::CommandLine,
            credentialType: CredentialType::CommandLine,
            requestId: is_string($requestId) ? $requestId : null,
            forPersonId: $forPerson->value,
            host: $this->operator->host(),
            systemAccount: $this->operator->account(),
        );
    }
}
