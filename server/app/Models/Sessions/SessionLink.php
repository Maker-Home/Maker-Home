<?php

declare(strict_types=1);

namespace App\Models\Sessions;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Sessions\SessionLinks;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One link a session lists of its own (docs/design.md EVT-11): a title and a URL, such as an
 * instructor's slides or a video, at its place in the session's list. Written only through
 * {@see SessionLinks}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $position Its place in the session's list, from 0.
 * @property string $title What it is called, one line.
 * @property string $description What it is, one line; empty for none.
 * @property string $url The URL, as the browsers' parser writes it in ASCII.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_links')]
#[Fillable(['session_id', 'position', 'title', 'description', 'url'])]
final class SessionLink extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'session_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'title' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'url' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the session.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['session_id' => AuditReference::toRecord(Session::class)];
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
            'session_id' => 'integer',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it: its title.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->title;
    }
}
