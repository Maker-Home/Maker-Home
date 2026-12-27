<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Integrations\PluginTone;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One cell of a table on a plugin's page (INT-6): the key of its column, and the field of its column's type filled and the others
 * null. A status is `text` with `tone`. A reference names its record's type in `recordType`, and the record
 * in `person` for a person, given as every mention of a person is (SEC-10), and in `reference` for any other;
 * both are null where the plugin named an id of no record.
 */
#[Example(['column' => 'state', 'text' => 'Paid', 'number' => null, 'money' => null, 'at' => null, 'boolean' => null, 'tone' => 'good', 'recordType' => null, 'person' => null, 'reference' => null])]
final readonly class PluginTableCell
{
    /**
     * @param  string  $column  The key of its column.
     * @param  ?string  $text  For `text` and `status`: the words.
     * @param  int|float|null  $number  For `number`: the number.
     * @param  ?Money  $money  For `money`: the amount, in minor units with its currency.
     * @param  ?\DateTimeInterface  $at  For `moment`: the moment.
     * @param  ?bool  $boolean  For `boolean`: yes or no.
     * @param  ?PluginTone  $tone  For `status`: how it reads; null for plain.
     * @param  ?PluginReferenceType  $recordType  For `reference`: the type of the record it names.
     * @param  ?Reference  $person  For a reference to a person: the person.
     * @param  ?Reference  $reference  For a reference to a record of any other type: the record, of the type `recordType` names.
     */
    public function __construct(
        public string $column,
        public ?string $text = null,
        public int|float|null $number = null,
        public ?Money $money = null,
        public ?\DateTimeInterface $at = null,
        public ?bool $boolean = null,
        public ?PluginTone $tone = null,
        public ?PluginReferenceType $recordType = null,
        #[References('person')] public ?Reference $person = null,
        #[References(References::RECORD_TYPE)] public ?Reference $reference = null,
    ) {}
}
