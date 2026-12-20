{{--
    The record of one audit entry (admin.audit.index): its type in words ($recordWords), and where the API
    names it through the record it belongs to, that record first, "{parent words} {parent name} › {record
    words}". Each name links to the list of that record's history; a name the API gives is the link's text with
    the id after it, small, and with none the id is the link's text. A database migration has no id: it is
    named by the name the trail keeps, as plain text with no link. $record is the entry's AuditRecord.
--}}
@if ($record->parent !== null)
    {{ $recordWords($record->parent->type) }}
    <a href="{{ route('admin.audit', ['recordType' => $record->parent->type, 'recordId' => $record->parent->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}" data-testid="auditRecordParent">@if ($record->parent->name !== null){{ $record->parent->name }}@else<code>{{ $record->parent->id }}</code>@endif</a>
    ›
@endif
{{ $recordWords($record->type) }}
@if ($record->id !== null)
    <a href="{{ route('admin.audit', ['recordType' => $record->type, 'recordId' => $record->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">@if ($record->name !== null)<span data-testid="auditRecordName">{{ $record->name }}</span>@else<code>{{ $record->id }}</code>@endif</a>
    @if ($record->name !== null)
        <code class="small">{{ $record->id }}</code>
    @endif
@elseif ($record->name !== null)
    <code data-testid="auditRecordName">{{ $record->name }}</code>
@endif
