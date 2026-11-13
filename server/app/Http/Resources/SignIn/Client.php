<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Enums\Contract\StringFormat;
use App\Models\SignIn\Client as ClientRecord;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A registered client, as the API gives it (docs/design.md API-14): never its secret.
 */
final readonly class Client
{
    /**
     * @param  PublicId  $id  The client's id, which it sends as `client_id`.
     * @param  string  $name  Its name.
     * @param  list<string>  $returnAddresses  The exact addresses the sign-in pages may send a person back to.
     * @param  \DateTimeInterface  $createdAt  When it was registered.
     * @param  \DateTimeInterface  $updatedAt  When it was last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Format(StringFormat::Uri)] public array $returnAddresses,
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
