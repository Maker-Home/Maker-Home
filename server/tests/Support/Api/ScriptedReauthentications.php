<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\CredentialType;
use App\Support\Api\Caller;

/**
 * The reauthentication records for tests: a reauthentication counts once the test has given it, and every question asked
 * is kept. A key that calls alone stands for one whatever the test scripted, as the real records answer.
 */
final class ScriptedReauthentications implements ReauthenticationVerifier
{
    /** Whether a reauthentication has been given. */
    public bool $given = false;

    /** Whether the call's claim on its reauthentication holds, or another call claimed it first. */
    public bool $claimHolds = true;

    /** A failure the next claim throws, once; null for none. */
    public ?\Throwable $claimThrows = null;

    /** @var list<array{Reauthentication, string, list<string>}> Each question: what was asked, the operation, the ids. */
    public array $asked = [];

    /**
     * Whether a reauthentication counts.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Reauthentication  $asked  What is asked for.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids in the path.
     */
    #[\Override]
    public function hasReauthentication(Caller $caller, Reauthentication $asked, string $operationId, array $recordIds): bool
    {
        $this->asked[] = [$asked, $operationId, $recordIds];

        return $this->given || ($caller->credential === CredentialType::IntegrationKey && $caller->scopes === []);
    }

    /**
     * Whether the claim holds, as the test scripted it, or the failure the test scripted for it.
     *
     * @throws \Throwable The failure scripted, once.
     */
    #[\Override]
    public function claim(): bool
    {
        $failure = $this->claimThrows;
        if ($failure !== null) {
            $this->claimThrows = null;

            throw $failure;
        }

        return $this->claimHolds;
    }
}
