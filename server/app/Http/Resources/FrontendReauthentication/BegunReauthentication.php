<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendReauthentication;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A reauthentication begun for a first-party frontend's dialog (SEC-59, SEC-2, API-13): what is
 * about to be done in the server's own words, the ways the person may answer, and until when.
 *
 * A person who has a second factor is offered only the ways that are one: a passkey only where one of
 * theirs belongs to the frontend's address, and a recovery code while they have one unused. A person who
 * has none is offered their password, where they have one, and an emailed link.
 */
#[Example(['id' => 'Bs5kD8tL', 'action' => 'Change the role grants of Sample Member.', 'records' => ['Sample Member'], 'ways' => ['password'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => '2030-05-04T18:40:00Z'])]
final readonly class BegunReauthentication
{
    /**
     * @param  PublicId  $id  The reauthentication's id, the same while the reauthentication waits however often it is begun again.
     * @param  string  $action  What is about to be done, as one sentence in the server's own words.
     * @param  list<string>  $records  The records it is for, each in its part's words or by its id; empty for an action on no one record.
     * @param  list<AuthenticationWay>  $ways  The ways the person may give it, in the order a dialog offers them; none when they have no way here, and then `elsewhere` says why.
     * @param  bool  $passwordInUse  Whether giving it also asks the password the person uses now, in `passwordInUse`, beside the way.
     * @param  array<string, mixed>|null  $passkeyOptions  The options of a new passkey challenge for the browser's passkey call, good for one answer; null unless a passkey is one of the ways.
     * @param  bool  $elsewhere  Whether the person has a passkey and none that belongs to the frontend's address, so their passkey works only on the sign-in pages at another address.
     * @param  \DateTimeInterface  $expiresAt  After which it cannot be given.
     */
    public function __construct(
        public PublicId $id,
        public string $action,
        public array $records,
        public array $ways,
        public bool $passwordInUse,
        public ?array $passkeyOptions,
        public bool $elsewhere,
        public \DateTimeInterface $expiresAt,
    ) {}
}
