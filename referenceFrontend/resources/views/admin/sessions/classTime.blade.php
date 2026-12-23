{{--
    The Class time card of a class's attendance page: each instructor with the scheduled day and times and when
    they started and ended the class, with Edit on each row (INS-1, INS-2). $classTime is the list as read, "Not
    recorded" where an instructor has no times, a corrected row marked Corrected. Edit opens the row's form in a
    modal and is drawn disabled where the admin may not correct a time entry; a refusal of the list is drawn in
    the server's words; the card is the part #classTime, which an Edit's save redraws in place.
--}}
<section id="classTime" data-mh-part class="card mt-4" aria-labelledby="classTimeTitle" data-testid="classTime">
    <div class="card-header">
        <h2 class="card-title" id="classTimeTitle">Class time</h2>
    </div>
    @if ($classTime['refused'] !== null)
        <div class="card-body" data-testid="classTimeRefused"><x-refusal :refusal="$classTime['refused']" /></div>
    @else
        <x-table label="Class time" :headings="['Instructor', 'Scheduled', 'Started', 'Ended', 'Edit']" :actions="true">
            @foreach ($classTime['rows'] as $row)
                <tr data-testid="classTimeRow">
                    <td>{{ $row['instructor'] }} @if ($row['corrected'])<x-status tone="info" data-testid="classTimeCorrected">Corrected</x-status>@endif</td>
                    <td>{{ $row['scheduled'] }}</td>
                    <td>{{ $row['started'] }}</td>
                    <td>{{ $row['ended'] }}</td>
                    <td>
                        <x-button small :href="$row['edit']" modal target="classTime" testid="editClassTime" operation="correctTimeEntry">Edit</x-button>
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
</section>
