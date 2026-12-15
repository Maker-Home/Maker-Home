<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\IntegrationKey as IntegrationKeyResource;
use App\Http\Resources\IntegrationKeys\KeyHardware;
use App\Http\Resources\IntegrationKeys\KeySend;
use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Http\Resources\Reference;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\IntegrationKeys\KeyHealthDetails;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Contracts\Config\Repository;

/**
 * The answers for integration keys (docs/design.md API-22, INT-14, PRM-8, SEC-10, SEC-28): the one place
 * a key's answer is put together for a caller, each fact read once for all the keys of an answer. Its
 * health is {@see KeyHealth}'s, where it stands {@see IntegrationKeyService::getStatuses()}'s, and its
 * recent unusual uses {@see KeyUnusualUses}'. Its maker is named as a person summary, the person kept
 * where they were merged into another record (R73), and only to a caller who may see that person's name:
 * whole or not at all (R129), so no answer about a key brings its maker's record. A key just made or
 * replaced is answered with its text, the server's own address and the fingerprint of the server's
 * certificate where it is self-signed, as text and as a QR code, the same for every key ({@see made()}).
 */
final readonly class KeyResources
{
    /**
     * @param  IntegrationKeyService  $keys  Where each stands, and who made each.
     * @param  KeyHealth  $health  When each last called and whether it is quiet.
     * @param  KeyUnusualUses  $uses  The recent unusual uses of each.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  Repository  $config  The server's own address, `app.url`.
     * @param  ServerCertificate  $certificate  The fingerprint of the server's certificate where it is self-signed.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private KeyUnusualUses $uses,
        private PersonMentions $mentions,
        private Repository $config,
        private ServerCertificate $certificate,
    ) {}

    /**
     * The answer for a key just made or replaced, which carries its text this once.
     *
     * @param  MadeKey  $made  The key and its text.
     * @param  Caller  $caller  Who made or replaced it.
     * @param  ?KeySend  $send  Whether the hardware it was sent to took it; null where it was not sent.
     */
    public function made(MadeKey $made, Caller $caller, ?KeySend $send = null): MadeIntegrationKey
    {
        $url = $this->config->get('app.url');

        return MadeIntegrationKey::of($made, $this->one($made->key, $caller), rtrim(is_string($url) ? $url : '', '/'), $this->certificate->fingerprint(), $send);
    }

    /**
     * The answer for one key.
     *
     * @param  IntegrationKey  $key  The key, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(IntegrationKey $key, Caller $caller): IntegrationKeyResource
    {
        return $this->of([$key], $caller)[0];
    }

    /**
     * The answers for some keys, in their order.
     *
     * @param  list<IntegrationKey>  $keys  The keys, saved.
     * @param  Caller  $caller  Who is asking.
     * @return list<IntegrationKeyResource>
     */
    public function of(array $keys, Caller $caller): array
    {
        $health = $this->health->of($keys);
        $makers = $this->keys->makersOf($keys);
        $standings = $this->keys->getStatuses($keys, $makers);
        $uses = $this->uses->of($keys);
        $shown = $this->mentions->givenTo($caller);
        $hardware = $this->hardwareOf($keys);
        $resources = [];
        foreach ($keys as $key) {
            $maker = $makers[$key->id];
            $resources[] = IntegrationKeyResource::of(
                $key,
                $health[$key->id] ?? new KeyHealthDetails(null, false),
                $standings[$key->id],
                $maker !== null && $shown($maker) ? Reference::of($maker) : null,
                $uses[$key->id],
                $key->hardware_id === null || ! isset($hardware[$key->hardware_id]) ? null : KeyHardware::of($hardware[$key->hardware_id]),
            );
        }

        return $resources;
    }

    /**
     * The hardware some keys are tied to, read in one statement for all of them.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return array<int, Hardware> By the piece's row key.
     */
    private function hardwareOf(array $keys): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (IntegrationKey $key): ?int => $key->hardware_id, $keys), static fn (?int $id): bool => $id !== null)));
        $pieces = [];
        foreach ($ids === [] ? [] : Hardware::query()->whereKey($ids)->get() as $piece) {
            $pieces[$piece->id] = $piece;
        }

        return $pieces;
    }
}
