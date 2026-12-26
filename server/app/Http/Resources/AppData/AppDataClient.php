<?php

declare(strict_types=1);

namespace App\Http\Resources\AppData;

use App\Models\SignIn\Client;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The app an object of app data belongs to, as the API gives it beside the object (API-27,
 * API-14): the registered client's id and name.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Member app'])]
final readonly class AppDataClient
{
    /**
     * @param  PublicId  $id  The client's id, which it sends as `client_id`.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a client.
     */
    public static function of(Client $client): self
    {
        return new self($client->publicId(), $client->name);
    }
}
