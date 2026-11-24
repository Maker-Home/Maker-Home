{{--
    The Class time card of a class's attendance page (admin/events/attendance.blade.php, INS-1, INS-2), as
    $classTime says (App\Http\Controllers\Admin\Events\ClassTimeCard): each instructor at each meeting,
    with the meeting's day, the scheduled times, and when they started and ended it, or "Not recorded";
    a row that was corrected is marked Corrected. Edit opens the row's form in a modal, and is drawn
    disabled where the admin may not call correctTimeEntry. A refusal of the list is drawn in the server's words. The
    card is the part #classTime, which an Edit's save redraws in place.
--}}
<section id="classTime" data-mh-part class="card mt-4" aria-labelledby="classTimeTitle" data-testid="classTime">
    <div class="card-header">
        <h2 class="card-title" id="classTimeTitle">Class time</h2>
    </div>
    @if ($classTime['refused'] !== null)
        <div class="card-body" data-testid="classTimeRefused"><x-refusal :refusal="$classTime['refused']" /></div>
    @else
        <x-table label="Class time" :headings="['Meeting', 'Instructor', 'Scheduled', 'Started', 'Ended', 'Edit']" :actions="true">
            @foreach ($classTime['rows'] as $row)
                <tr data-testid="classTimeRow">
                    <td>{{ $row['day'] }}</td>
                    <td>{{ $row['instructor'] }} @if ($row['corrected'])<span class="badge bg-info-lt" data-testid="classTimeCorrected">Corrected</span>@endif</td>
                    <td>{{ $row['scheduled'] }}</td>
                    <td>{{ $row['started'] }}</td>
                    <td>{{ $row['ended'] }}</td>
                    <td>
                        <x-permitted-action operation="correctTimeEntry" label="Edit" testid="editClassTime" small>
                            <a class="btn btn-sm btn-outline-primary" href="{{ $row['edit'] }}" data-mh-modal data-mh-target="classTime" data-testid="editClassTime">Edit</a>
                        </x-permitted-action>
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
</section>
