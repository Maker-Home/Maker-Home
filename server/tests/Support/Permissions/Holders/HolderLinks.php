<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Contracts\ActorContext;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\ExchangedLink;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Tests\Support\FakeActorContext;

/**
 * The callers of the permission tests' world who stand in `scopeSubject`: a token of a single-purpose link,
 * issued for one record and exchanged, which reaches that record and what is under it (API-24, SEC-32). For each
 * type of link the first records it stands for are read once, each with the filter of the records a path may name
 * under it, as {@see HolderWorld} reads a filter.
 */
final class HolderLinks
{
    /** The table of the records each type of link is issued for. */
    private const array TABLES = [
        'payOverdue' => 'recovery_cases',
        'confirmSubscription' => 'list_subscription_requests',
        'manageSubscriptions' => 'message_addresses',
        'manageRegistration' => 'event_registrations',
        'confirmRegistrationAddress' => 'event_registrations',
        'waitlistEntry' => 'event_waitlist_entries',
        'membershipInvitation' => 'membership_invitations',
        'signatureRequest' => 'signature_requests',
        'noShowAppeal' => 'event_registrations',
        'classReview' => 'class_reviews',
    ];

    /** How many records of a type are kept, the first it stands for. */
    private const int KEPT = 3;

    /** @var array<string, list<array{0: string, 1: array<string, list<int>>}>> The records each type stands for, by type, read once. */
    private array $subjects = [];

    /**
     * @param  Application  $app  The run's application.
     * @param  ConnectionInterface  $db  The run's database.
     */
    public function __construct(
        private readonly Application $app,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * The first records a type of link stands for, each by its public id with the filter of the records a path may
     * name under it: the record, its person's records, and a case's invoices.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @return list<array{0: string, 1: array<string, list<int>>}>
     */
    public function subjects(SinglePurposeLinkType $type): array
    {
        if (isset($this->subjects[$type->value])) {
            return $this->subjects[$type->value];
        }
        $types = $this->app->make(SinglePurposeLinkTypes::class);
        $table = self::TABLES[$type->value];
        $columns = array_map(static fn (object $row): string => (string) ((array) $row)['column_name'], $this->db->select('select column_name from information_schema.columns where table_schema = current_schema() and table_name = ?', [$table]));
        $found = [];
        foreach ($this->db->table($table)->orderBy('created_at')->orderBy('id')->limit(60)->get(['id', 'public_id', ...array_intersect(['person_id'], $columns)])->all() as $row) {
            $row = (array) $row;
            if (count($found) === self::KEPT || ! $types->stands($type, (string) $row['public_id'])) {
                continue;
            }
            $filter = [$table.'.id' => [(int) $row['id']]];
            if (isset($row['person_id'])) {
                $filter['people.id'] = [(int) $row['person_id']];
            }
            if ($type === SinglePurposeLinkType::PayOverdue) {
                $filter['invoices.id'] = array_values(array_map(static fn (object $line): int => (int) ((array) $line)['k'], $this->db->select('select distinct l.invoice_id as k from invoice_lines l join recovery_case_lines c on c.invoice_line_id = l.id where c.recovery_case_id = ?', [(int) $row['id']])));
            }
            $found[] = [(string) $row['public_id'], $filter];
        }

        return $this->subjects[$type->value] = $found;
    }

    /**
     * A link of a type issued for a record and exchanged for its token: made inside the call's transaction, so
     * nothing of it is left after the call.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The record's public id.
     *
     * @throws \LogicException When the link is refused.
     */
    public function token(SinglePurposeLinkType $type, string $recordId): string
    {
        $links = $this->app->make(SinglePurposeLinkService::class);
        $exchanged = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($links, $type, $recordId): ExchangedLink|Refusal {
            $secret = $links->issue($type, $recordId);

            return $secret instanceof Refusal ? $secret : $links->exchange($secret, '203.0.113.9');
        });
        if ($exchanged instanceof Refusal) {
            throw new \LogicException('A link was refused: '.$exchanged->devMessage);
        }

        return $exchanged->token;
    }
}
