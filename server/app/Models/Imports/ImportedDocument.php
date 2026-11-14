<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Integrations\ImportKind;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Imports\ImportedDocuments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One invoice or payment an import read in full from a source that gives outlines (docs/design.md MIG-2,
 * MIG-3): the moment the source said it last changed, as the source's own clock writes it, and whether it
 * was brought here. One for each document of a source. Written only through {@see ImportedDocuments}; a
 * later run that reads the document in full again brings both facts up to date.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The import source's plugin record.
 * @property ImportKind $kind Invoices or payments.
 * @property string $source_reference The source's own id for the document.
 * @property ?CarbonImmutable $source_changed_at When the source said it last changed, as it gave it in full; null where it said nothing.
 * @property bool $brought Whether it is brought here.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('imported_documents')]
#[Fillable(['plugin_id', 'kind', 'source_reference', 'source_changed_at', 'brought'])]
final class ImportedDocument extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The source's id and its moment name nobody.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'kind' => AuditClass::Ordinary,
            'source_reference' => AuditClass::Ordinary,
            'source_changed_at' => AuditClass::Ordinary,
            'brought' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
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
            'plugin_id' => 'integer',
            'kind' => ImportKind::class,
            'source_changed_at' => 'immutable_datetime',
            'brought' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
