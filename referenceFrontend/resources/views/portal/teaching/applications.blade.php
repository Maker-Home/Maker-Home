{{--
    "Your applications" on the Teaching page (App\Services\Portal\TeachingBoard, EVT-41, POR-12), drawn
    where the person has an open application to teach, or where their applications could not be read.
    $applications is the refusal of its read, drawn in its place, or its rows
    (App\Support\Portal\OpenInstructorApplication): the course, what they wrote they know, the day they
    applied, and Withdraw, behind the kit's "are you sure".
--}}
@use('App\Support\Api\ShownRefusal')
<x-card title="Your applications" id="instructorApplicationsTitle" testid="instructorApplications" flush>
    @if ($applications instanceof ShownRefusal)
        <div class="card-body" data-testid="instructorApplicationsRefused"><x-refusal :refusal="$applications" /></div>
    @else
        <x-table label="Your applications" :headings="['Course', 'What you know', 'Applied', 'Withdraw']" actions>
            @foreach ($applications as $application)
                <tr data-testid="instructorApplication">
                    <td>{{ $application->course }}</td>
                    <td>{{ $application->note }}</td>
                    <td>{{ $application->applied }}</td>
                    <td>
                        <x-confirm-action :id="'withdrawApplication'.$loop->index" testid="withdrawApplication" label="Withdraw" title="Withdraw your application?" confirm="Withdraw" method="delete"
                                          :action="$application->withdraw" small :target="\App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD" />
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
</x-card>
