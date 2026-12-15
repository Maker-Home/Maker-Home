{{--
    "Your applications" on the page of classes (App\Services\Portal\TeachingBoard, EVT-41, POR-12), drawn
    where the person has an open application to teach, or where their applications could not be read.
    $applications is the refusal of its read, drawn in its place, or its rows
    (App\Support\Portal\OpenInstructorApplication): the program, what they wrote they know, the day they
    applied, and Withdraw, behind the kit's "are you sure".
--}}
@use('App\Support\Api\ShownRefusal')
<x-card title="Your applications" id="instructorApplicationsTitle" testid="instructorApplications" flush>
    @if ($applications instanceof ShownRefusal)
        <div class="card-body" data-testid="instructorApplicationsRefused"><x-refusal :refusal="$applications" /></div>
    @else
        <x-table label="Your applications" :headings="['Program', 'What you know', 'Applied', 'Withdraw']" actions>
            @foreach ($applications as $application)
                <tr data-testid="instructorApplication">
                    <td>{{ $application->program }}</td>
                    <td>{{ $application->note }}</td>
                    <td>{{ $application->applied }}</td>
                    <td>
                        <x-confirm-action :id="'withdrawApplication'.$loop->index" testid="withdrawApplication" label="Withdraw" title="Withdraw your application?" confirm="Withdraw" method="delete"
                                          :action="$application->withdraw" small :target="\App\Http\Controllers\Portal\Classes\ShowClasses::BOARD"
                                          :etag="old(\App\Http\Controllers\Portal\Teaching\WithdrawInstructorApplication::APPLICATION) === $application->id ? \App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Teaching\WithdrawInstructorApplication::FORM, $application->etag) : $application->etag">
                            <x-slot:fields><input type="hidden" name="{{ \App\Http\Controllers\Portal\Teaching\WithdrawInstructorApplication::APPLICATION }}" value="{{ $application->id }}"></x-slot:fields>
                        </x-confirm-action>
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
</x-card>
