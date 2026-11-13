<?php

declare(strict_types=1);

namespace App\Http\Resources\Providers;

use App\Enums\Integrations\ProviderFaultKind;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * One time a provider threw, timed out or answered nonsense, caught at the boundary of its contract, as
 * the API gives it (docs/design.md INT-11).
 */
final readonly class ProviderFault
{
    /**
     * @param  PublicId  $id  The fault's id.
     * @param  \DateTimeInterface  $at  When it happened.
     * @param  ProviderFaultKind  $kind  How the provider failed.
     * @param  string  $summary  What happened, as the guard recorded it.
     * @param  ?PublicId  $requestId  The request it happened in; null in work no request led to.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $at,
        public ProviderFaultKind $kind,
        public string $summary,
        public ?PublicId $requestId,
    ) {}

    /**
     * The answer for a stored fault.
     *
     * @param  \stdClass  $row  The row, with `public_id`, `occurred_at`, `kind`, `summary` and `request_id`.
     *
     * @throws \LogicException When a stored id or kind is not one the table writes.
     */
    public static function of(\stdClass $row): self
    {
        $id = PublicId::fromText((string) $row->public_id);
        $kind = ProviderFaultKind::tryFrom((string) $row->kind);
        $requestId = is_string($row->request_id) ? PublicId::fromText($row->request_id) : null;
        if (! $id instanceof PublicId || $kind === null) {
            throw new \LogicException('A provider fault holds an id and a kind the table writes.');
        }

        return new self($id, CarbonImmutable::parse((string) $row->occurred_at)->utc(), $kind, (string) $row->summary, $requestId instanceof PublicId ? $requestId : null);
    }
}
