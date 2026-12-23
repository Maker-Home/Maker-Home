<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\Hooks\BuildingHttp;
use App\Contracts\SettingsReader;
use App\Enums\Hardware\HardwareKeyDelivery;
use App\Enums\Hardware\KeySendFailure;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\AuditPath;
use App\Services\Database\CommitBeforeCallOut;
use App\Services\Hooks\CheckedBuildingHttp;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\HardwareSettings;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends a new key to a piece of hardware whose type says its key is sent, since it has no scanner (HW-4,
 * SEC-65, SEC-68): one call, by the checked call into the building that hooks use, to the IPv4 address an
 * admin typed, at the fixed port and path a piece listens on before it has any setting.
 *
 * A send that could never be taken makes no key, and the piece is asked whether it is there and in its
 * first hour last before the key is made. The key made is kept whatever the piece answers to the send, so a
 * key not taken is sent again by replacing it. The send waits 15 seconds, since the piece checks the key
 * with the server before it answers, and its body, the key, the address at which legacy hardware reaches
 * this server and the piece's settings (HW-17), crosses the building's network in the clear. Each send is
 * recorded on the key's audit trail, in a transaction of its own after the key's: the address it went to,
 * whether the piece took it and why not, and never the key's text.
 */
final readonly class HardwareKeySend
{
    /** The field the address is sent in. */
    public const string FIELD = 'sendTo';

    /**
     * @param  BuildingHttp  $building  The checked call into the building.
     * @param  SettingsReader  $settings  The address legacy hardware calls, and whether plain HTTP is on.
     * @param  ConnectionResolverInterface  $connections  The transaction of the send's audit entry. Its default connection is asked at each call.
     * @param  AuditPath  $audit  Records the send on the key.
     * @param  LoggerInterface  $log  Told of a piece that did not say it will take a key.
     * @param  CommitBeforeCallOut  $commit  Saves the key before it is sent.
     * @param  HardwareSecretSettings  $secrets  The piece's settings as its own read gives them, sent with its key.
     */
    public function __construct(
        private BuildingHttp $building,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
        private AuditPath $audit,
        private LoggerInterface $log,
        private CommitBeforeCallOut $commit,
        private HardwareSecretSettings $secrets,
    ) {}

    /**
     * Whether a key may be sent to a piece at an address now: its type's key is sent, the address legacy
     * hardware calls is set, plain HTTP for legacy hardware is on, and the server may call the address.
     *
     * @param  string  $address  The piece's IPv4 address, as sent.
     * @return true|Refusal A refusal with code `invalidArgument` naming the address's field, in words that
     *                      say what to do.
     */
    public function check(Hardware $hardware, string $address): true|Refusal
    {
        $fault = match (true) {
            $hardware->typeOf()->keyDelivery() !== HardwareKeyDelivery::Sent => 'This hardware takes its key from the page, so it is not sent.',
            $this->settings->text(HardwareSettings::SERVER_ADDRESS) === '' => 'Set the server\'s address for legacy hardware in Settings first.',
            ! $this->settings->boolean(HardwareSettings::PLAIN_HTTP_ENABLED) => 'Turn on plain HTTP for legacy hardware in Settings first.',
            $this->building->check(CheckedBuildingHttp::setUpUrlOf($address)) !== true => 'That address isn\'t on the building\'s network.',
            default => null,
        };

        return $fault === null ? true : StandardRefusals::invalidArgument([self::FIELD => $fault], 'The key cannot be sent to this hardware at this address now (HW-4).');
    }

    /**
     * Ask the piece at an address whether it is there and in its first hour, so takes a key now: 204 says
     * yes, and anything else, or no answer within 5 seconds, is a refusal and a warning in the log with the
     * address asked and the status answered. The refused call rolls back whole, so it leaves no entry on the
     * audit trail.
     *
     * @param  string  $address  The piece's IPv4 address, as sent, which passed the check.
     * @return true|Refusal A refusal with code `invalidArgument` naming the address's field, in words that
     *                      say what to do.
     */
    public function probe(Hardware $hardware, string $address): true|Refusal
    {
        $asked = CheckedBuildingHttp::setUpUrlOf($address);
        $response = $this->building->get($asked, CheckedBuildingHttp::PROBE_SECONDS);
        $status = $response instanceof Refusal || $response->failure !== null ? null : $response->status;
        if ($status === 204) {
            return true;
        }
        $this->log->warning('Hardware did not say it will take a key', ['hardwareId' => $hardware->public_id, 'asked' => $asked, 'status' => $status]);
        $fault = $status === 403
            ? 'The reader is past its first hour. Restart it, or switch it off and on, then send again.'
            : 'No reader answered at that address. Check the address and that it is switched on.';

        return StandardRefusals::invalidArgument([self::FIELD => $fault], 'The piece at this address did not say it will take a key now, so none was made (HW-4).');
    }

    /**
     * Commit the key, send it to the piece, record the send on the key, and say whether the piece took it.
     * The caller's transaction is committed first, since the piece's check of the key reaches the server on a
     * connection of its own and must find it; the send runs outside any transaction.
     *
     * @param  IntegrationKey  $record  The key's record, made or replaced just now.
     * @param  string  $address  The piece's IPv4 address, which passed the check and the probe.
     * @param  string  $key  The key's text, made just now.
     * @return ?KeySendFailure Why the piece did not take the key; null where it did.
     */
    public function send(Hardware $hardware, IntegrationKey $record, string $address, #[\SensitiveParameter] string $key): ?KeySendFailure
    {
        $body = json_encode([
            'key' => $key,
            'server' => rtrim($this->settings->text(HardwareSettings::SERVER_ADDRESS), '/'),
            'settings' => (object) $this->secrets->ownValues($hardware),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sentTo = CheckedBuildingHttp::setUpUrlOf($address);
        $this->commit->commit();
        $response = $this->building->post($sentTo, $body, ['Content-Type' => 'application/json'], CheckedBuildingHttp::SET_UP_SECONDS);
        $failure = $response instanceof Refusal ? KeySendFailure::NoAnswer : KeySendFailure::of($response->failure === null ? $response->status : null);
        $this->connections->connection()->transaction(function () use ($record, $sentTo, $failure): void {
            $this->audit->recordSent($record, $sentTo, ['keyTaken' => $failure === null, 'keyNotTakenReason' => $failure?->value]);
        });

        return $failure;
    }
}
