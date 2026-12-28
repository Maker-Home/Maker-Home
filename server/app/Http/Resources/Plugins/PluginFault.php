<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\PluginFaultType;
use App\Support\Contract\Example;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * One time a plugin threw, timed out or answered nonsense, caught at the boundary of its contract, as
 * the API gives it (INT-11).
 */
#[Example(['id' => 'Bs5kD8tL', 'at' => '2030-05-04T18:30:00Z', 'type' => 'timedOut', 'action' => 'paymentInterface.charge', 'summary' => 'It did not answer within 10 seconds.', 'detail' => "App\\Contracts\\Capabilities\\PluginTimedOut: It did not answer within 10 seconds.\nLimit: 10 seconds", 'requestId' => 'Pm3xR7cV'])]
final readonly class PluginFault
{
    /**
     * @param  PublicId  $id  The fault's id.
     * @param  \DateTimeInterface  $at  When it happened.
     * @param  PluginFaultType  $type  How the plugin failed.
     * @param  string  $action  What the plugin was asked to do, as `<capability>.<call>`: a name of code, as
     *                          the plugin's capability is, for a client to put in words of its own. Empty
     *                          where none was recorded.
     * @param  string  $summary  What happened, as the guard recorded it, in words alone.
     * @param  ?string  $detail  The throw behind the fault, for a developer: its class and message, the causes
     *                           under it, the call out it names as a method and an address, and the time
     *                           limit the call had, one on each line. Every address is stripped of its query
     *                           string and every secret masked. Null where nothing more than the summary is known.
     * @param  ?PublicId  $requestId  The request it happened in; null in work no request led to.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $at,
        public PluginFaultType $type,
        public string $action,
        public string $summary,
        public ?string $detail,
        public ?PublicId $requestId,
    ) {}

    /**
     * The answer for a stored fault.
     *
     * @param  \stdClass  $row  The row, with `public_id`, `occurred_at`, `type`, `action`, `summary`, `detail` and `request_id`.
     *
     * @throws \LogicException When a stored id or type is not one the table writes.
     */
    public static function of(\stdClass $row): self
    {
        $id = PublicId::fromText((string) $row->public_id);
        $type = PluginFaultType::tryFrom((string) $row->type);
        $requestId = is_string($row->request_id) ? PublicId::fromText($row->request_id) : null;
        if (! $id instanceof PublicId || $type === null) {
            throw new \LogicException('A plugin fault holds an id and a type the table writes.');
        }

        return new self($id, CarbonImmutable::parse((string) $row->occurred_at)->utc(), $type, (string) $row->action, (string) $row->summary, is_string($row->detail) ? $row->detail : null, $requestId instanceof PublicId ? $requestId : null);
    }
}
