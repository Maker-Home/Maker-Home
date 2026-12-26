<?php

declare(strict_types=1);

namespace App\Http\Resources\AppData;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * What one app keeps about one person (API-27): one JSON object, the app's own, which the
 * server stores and gives back and reads no meaning into. Only the person reads it, through that app,
 * or through a personal token. It is no part of the person's record.
 */
#[Example(['personId' => 'Lt4wQ9zN', 'data' => ['theme' => 'dark', 'pinnedTools' => ['Lt4wQ9zN']]])]
final readonly class AppData implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  The person it is about.
     * @param  AppDataClient  $client  The app that keeps it.
     * @param  \stdClass  $data  The object the app keeps, whose properties are the app's own; an empty object where nothing is kept.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public AppDataClient $client,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public \stdClass $data,
    ) {}

    /**
     * The answer for what an app keeps about a person.
     *
     * @param  \stdClass  $data  The object kept.
     */
    public static function of(Person $person, Client $client, \stdClass $data): self
    {
        return new self($person->publicId(), AppDataClient::of($client), $data);
    }

    /**
     * The person it is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
