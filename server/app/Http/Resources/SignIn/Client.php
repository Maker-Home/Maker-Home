<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Enums\Contract\StringFormat;
use App\Models\SignIn\Client as ClientRecord;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A registered client, as the API gives it (API-14): never its secret.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Member app', 'redirectUris' => ['https://app.example.org/signedIn'], 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class Client
{
    /**
     * @param  PublicId  $id  The client's id, which it sends as `client_id`.
     * @param  string  $name  Its name.
     * @param  list<string>  $redirectUris  The exact addresses the sign-in pages may send a person back to.
     * @param  \DateTimeInterface  $createdAt  When it was registered.
     * @param  \DateTimeInterface  $updatedAt  When it was last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Format(StringFormat::Uri)] #[AtMost(ClientRecord::MOST_REDIRECT_URIS)] public array $redirectUris,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a client.
     *
     * @param  ClientRecord  $client  The client, saved.
     */
    public static function of(ClientRecord $client): self
    {
        return new self($client->publicId(), $client->name, $client->redirect_uris, $client->created_at, $client->updated_at);
    }
}
