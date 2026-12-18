<?php

declare(strict_types=1);

namespace App\Models\Feedback;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Feedback\FeedbackClose;
use App\Enums\Feedback\FeedbackType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Feedback\FeedbackReports;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A feedback report (docs/design.md ADM-19): what a signed-in person sent with the Feedback button. The
 * person, when it arrived and the release the server ran are the server's own facts; everything else is what
 * the page said, kept as the page's claim. Whether it is new is worked out from how it was closed, never
 * stored apart. Its screenshot and recording are stored files of it. Written only through
 * {@see FeedbackReports}.
 *
 * It belongs to the person who sent it, whose relationship to a caller the permission function reads.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Who sent it.
 * @property string $report_uuid The id the page gave the report, a UUID in lower case.
 * @property FeedbackType $type
 * @property string $message What the person typed.
 * @property string $url The page's address, as the page gave it.
 * @property ?string $title The page's title, as the page gave it.
 * @property ?string $referrer The page before, as the page gave it.
 * @property string $widget_version The Feedback widget's version, as the page gave it.
 * @property CarbonImmutable $opened_at When the panel was opened, as the page said.
 * @property CarbonImmutable $sent_at When Send was pressed, as the page said.
 * @property ?string $page_release The release the page said it was, as the page gave it.
 * @property ?array<string, mixed> $client The browser's details, as the page gave them.
 * @property list<array<string, mixed>> $errors The errors the page had, oldest first.
 * @property list<array<string, mixed>> $requests The requests the page made, oldest first.
 * @property list<array<string, mixed>> $pages The pages a recording went through, oldest first.
 * @property array<string, array<string, mixed>> $attachments What the page said of its screenshot and recording.
 * @property ?string $release The commit the server ran when it arrived; null where it could not be read.
 * @property ?CarbonImmutable $closed_at When it was closed; null while it is new.
 * @property ?FeedbackClose $closed_as How it was closed; null while it is new.
 * @property ?int $closed_by_person_id Who closed it; null while it is new, or for a key's close.
 * @property ?int $closed_by_integration_key_id The integration key that closed it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at When it arrived.
 * @property CarbonImmutable $updated_at
 */
#[Table('feedback_reports')]
#[Fillable(['person_id', 'report_uuid', 'type', 'message', 'url', 'title', 'referrer', 'widget_version', 'opened_at', 'sent_at', 'page_release',
    'client', 'errors', 'requests', 'pages', 'attachments', 'release', 'closed_at', 'closed_as', 'closed_by_person_id', 'closed_by_integration_key_id'])]
final class FeedbackReport extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'closed_by_person_id'];

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'person_id', 'report_uuid', 'type', 'message', 'url', 'title', 'referrer', 'widget_version', 'opened_at', 'sent_at', 'page_release',
            'client', 'errors', 'requests', 'pages', 'attachments', 'release', 'closed_at', 'closed_as', 'closed_by_person_id', 'closed_by_integration_key_id'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'person_id' => AuditReference::toOwner(Person::class),
            'closed_by_person_id' => AuditReference::toRecord(Person::class),
            'closed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a feedback report through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The person it belongs to: the one who sent it.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of a feedback report does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
        $this->save();
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'person_id' => 'integer',
            'type' => FeedbackType::class,
            'opened_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'client' => 'array',
            'errors' => 'array',
            'requests' => 'array',
            'pages' => 'array',
            'attachments' => 'array',
            'closed_at' => 'immutable_datetime',
            'closed_as' => FeedbackClose::class,
            'closed_by_person_id' => 'integer',
            'closed_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
