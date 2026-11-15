<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Services\Audit\AuditReader;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * Lists every person who, through one frontend's key since a moment, signed in, set a password, or was
 * shown a new authenticator's secret or new recovery codes (docs/design.md SEC-29, SEC-19, API-13): the
 * people whose secrets a frontend's host that was read may have learned, for the written response to it.
 * They are found in the audit trail by the key that vouched for each call ({@see AuditReader::vouchedBy()}),
 * and the response then switches off their passwords and removes their second factors. A passkey is not
 * listed, since a read frontend cannot copy one.
 *
 * It only reads, so a run with `--dry-run=no` reads the same and writes nothing. The key is named by its
 * public id, revoked or not, and the moment in ISO 8601; a key not on file or a moment that does not read
 * is refused. Each person is one row, with what was done through the key and when it was last done.
 *
 *     mh oneoff people-through-key <key id> <moment in ISO 8601, with its offset>
 */
#[Signature('mh:oneoff:people-through-key {integrationKeyId : The public id of the frontend\'s key, revoked or not} {since : The moment to look from, in ISO 8601 with its offset}')]
#[Description('List everyone who signed in, set a password or was shown a new secret or recovery codes through a frontend\'s key since a moment')]
final class PeopleThroughKeyCommand extends OneOffCommand
{
    /** What each kind of record the key vouched for says was done, in the order they are shown. */
    private const array DONE = [
        'signInSession' => 'signed in',
        'password' => 'set a password',
        'authenticator' => 'was shown a new authenticator\'s secret',
        'recoveryCode' => 'was shown new recovery codes',
    ];

    /** What the trail's action is for a record made. */
    private const string CREATED = 'created';

    /**
     * @param  AuditReader  $trail  Reads what the key vouched for.
     * @param  IntegrationKeyService  $keys  Finds the key, revoked or not.
     */
    public function __construct(
        private readonly AuditReader $trail,
        private readonly IntegrationKeyService $keys,
    ) {
        parent::__construct();
    }

    /**
     * List the people.
     *
     * @param  OneOffRun  $run  The run, which writes nothing whether or not it is dry.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $keyId = trim((string) $this->argument('integrationKeyId'));
        $key = $this->keys->find($keyId);
        if ($key === null) {
            $this->error("No integration key on file has the id {$keyId}. Nothing was read.");

            return self::FAILURE;
        }
        try {
            $since = CarbonImmutable::parse(trim((string) $this->argument('since')))->utc();
        } catch (InvalidFormatException) {
            $this->error('since is a moment in ISO 8601 with its offset. Nothing was read.');

            return self::FAILURE;
        }
        /** @var array<string, array{done: array<string, true>, last: CarbonImmutable}> $people */
        $people = [];
        foreach ($this->trail->vouchedBy($key->public_id, $since, array_keys(self::DONE)) as $entry) {
            if ($entry['personId'] === null || ($entry['recordKind'] !== 'password' && $entry['action'] !== self::CREATED)) {
                continue;
            }
            $people[$entry['personId']]['done'][$entry['recordKind']] = true;
            $people[$entry['personId']]['last'] = $entry['at'];
        }
        if ($people === []) {
            $this->info("Nobody signed in, set a password or was shown a new secret through the key {$key->short_code} ({$key->name}) since {$since->toIso8601ZuluString()}.");

            return self::SUCCESS;
        }
        $rows = [];
        foreach ($people as $personId => $person) {
            $done = array_values(array_intersect_key(self::DONE, $person['done']));
            $rows[] = [(string) $personId, implode(', ', $done), $person['last']->toIso8601ZuluString()];
        }
        $this->info(count($rows).' '.(count($rows) === 1 ? 'person' : 'people')." used the key {$key->short_code} ({$key->name}) since {$since->toIso8601ZuluString()}:");
        $this->table(['Person', 'Through the key', 'Last'], $rows);
        $this->line('Each of them: switch off their password and remove their second factors, so a password or a secret the frontend\'s host saw works nowhere.');

        return self::SUCCESS;
    }
}
