<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One browser a person is signed in on (SEC-21, POR-16): the device, when it was first
 * seen and last used, and whether it is the one the call was made from.
 */
#[Example(['id' => 'Bs5kD8tL', 'device' => 'Firefox on Linux', 'firstSeenAt' => '2030-01-15T14:05:00Z', 'lastUsedAt' => '2030-05-04T18:30:00Z', 'current' => true])]
final readonly class SignInSession implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The session's id.
     * @param  string  $device  A few words naming the device and browser.
     * @param  \DateTimeInterface  $firstSeenAt  When it was signed in.
     * @param  \DateTimeInterface  $lastUsedAt  When it was last used.
     * @param  bool  $current  Whether the call was made from it.
     * @param  PublicId  $personId  The person signed in, who names whose fields these are; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public string $device,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public \DateTimeInterface $firstSeenAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public \DateTimeInterface $lastUsedAt,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[Derived] public bool $current,
        private PublicId $personId,
    ) {}

    /**
     * The person signed in.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
