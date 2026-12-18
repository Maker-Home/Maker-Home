<?php

declare(strict_types=1);

namespace App\Models\AppData;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\SignIn\Client;
use App\Services\AppData\AppDataService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What one app keeps about one person (docs/design.md API-27): one JSON object, which the server stores
 * and gives back and reads no meaning into. A person with no row for an app has nothing kept for it.
 * The object is in the trail as having changed and never by its value, since nothing of it may reach a
 * record that outlives it. Read and written only through {@see AppDataService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property string $client_id The public id of the registered client, the app, that keeps it.
 * @property string $data The object, as JSON text.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('app_data')]
#[Fillable(['person_id', 'client_id', 'data'])]
final class AppData extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the object is the app's own, kept out of the trail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'client_id' => AuditClass::Ordinary,
            'data' => AuditClass::Secret,
        ];
    }

    /**
     * What each reference column refers to: the person, and the client by its id.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['person_id' => AuditReference::toRecord(Person::class), 'client_id' => AuditReference::toRecord(Client::class)];
    }

    /**
     * The trail names an app's data through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The columns' PHP types. The object stays JSON text, so that its objects are read as the objects they are.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
