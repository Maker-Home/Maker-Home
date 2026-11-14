<?php

declare(strict_types=1);

namespace App\Models\Pages;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Files\StoredFile;
use App\Models\People\WritesMoments;
use App\Services\Pages\PageFiles;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A file attached to a page (docs/design.md CNT-1, CNT-3): the name an admin put it at, unique on its page,
 * and the stored file it stands for, which the files part keeps for the page. Its id is what a page's body
 * names it by, and is kept when a file is put again at the same name. It is reached only through its
 * page, by someone who may see the page. Written only through {@see PageFiles}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $page_id
 * @property string $name The name it was put at.
 * @property int $stored_file_id The stored file, kept for the page.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at When it was last put.
 */
#[Table('page_files')]
#[Fillable(['page_id', 'name', 'stored_file_id'])]
final class PageFile extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a page's file is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'page_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'stored_file_id' => AuditClass::Ordinary,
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
            'page_id' => AuditReference::toRecord(Page::class),
            'stored_file_id' => AuditReference::toRecord(StoredFile::class),
        ];
    }

    /**
     * The name names the file in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['name'];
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
            'page_id' => 'integer',
            'stored_file_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
