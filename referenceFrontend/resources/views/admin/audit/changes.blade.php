{{--
    The field changes of one audit entry (admin.audit.index), one item each, as its audit class allows: a
    secret says it changed and was never recorded, a sensitive change with no values says they were removed
    or are not the reader's to see, and any other is "before → after", a sensitive one marked so. $changes are
    the changes to draw, $value puts a held value in words and $words a field's name.
--}}
@foreach ($changes as $change)
    <li data-testid="auditChange">
        <strong>{{ $words($change->field) }}</strong>
        @if ($named($change->auditClass) === 'secret')
            changed (a secret, never recorded)
        @elseif ($named($change->auditClass) === 'sensitive' && $change->before === null && $change->after === null)
            changed (the values were removed, or you do not have permission to see them)
        @else
            {{ $value($change->before) }} → {{ $value($change->after) }}
            @if ($named($change->auditClass) === 'sensitive')
                <span class="text-secondary small">(sensitive)</span>
            @endif
        @endif
    </li>
@endforeach
