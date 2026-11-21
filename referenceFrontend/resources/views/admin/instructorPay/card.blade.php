{{--
    The Instructor pay card of a course's page and of a class's page (INS-3), as $pay says
    (App\Http\Controllers\Admin\InstructorPay\InstructorPayCard): the arrangement in one line, "From the
    course." on a class that follows its course, and for a class taught by more than one each instructor
    with their percent, and "Equal parts" where they are. Edit opens the form in a modal, and Use the
    course's is a box that asks first; each is drawn only where $pay gives its address, and disabled where
    the person may not set the arrangement ($pay['mayChange']). A refusal of Use the
    course's is drawn at the card in the server's words. Every part works with script off. Each page that
    draws the card draws it inside its part #instructorPay, which Edit's save and Use the course's redraw
    with the page's other parts whose forms carry the course's or the class's version tag
    (ShowCourse::PAY_SAVED, or ShowEvent::PAY_SAVED; Use the course's is drawn on a class's page alone).
--}}
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayCard')
@php
    $payRefused = $faults->refusalFor(InstructorPayCard::CLEAR_FORM);
@endphp
<section class="card mt-3" aria-labelledby="instructorPayTitle" data-testid="instructorPay">
    <div class="card-header">
        <h2 class="card-title" id="instructorPayTitle">Instructor pay</h2>
        @if ($pay['edit'] !== null || $pay['clear'] !== null)
            <div class="card-actions btn-list">
                @if ($pay['edit'] !== null)
                    <x-permitted-action :when="$pay['mayChange']" label="Edit" testid="editInstructorPay" small>
                        @if ($pay['ofCourse'])
                            <a class="btn btn-outline-primary btn-sm" href="{{ $pay['edit'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Courses\ShowCourse::PAY_SAVED }}" data-testid="editInstructorPay">Edit</a>
                        @else
                            <a class="btn btn-outline-primary btn-sm" href="{{ $pay['edit'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowEvent::PAY_SAVED }}" data-testid="editInstructorPay">Edit</a>
                        @endif
                    </x-permitted-action>
                @endif
                @if ($pay['clear'] !== null)
                    <x-permitted-action :when="$pay['mayChange']" label="Use the course's" testid="useCoursePay" small>
                        <x-confirm-action id="useCoursePay" testid="useCoursePay" label="Use the course's" small title="Use the course's instructor pay?" confirm="Use the course's" method="delete" :action="$pay['clear']" :target="\App\Http\Controllers\Admin\Events\ShowEvent::PAY_SAVED"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), InstructorPayCard::CLEAR_FORM, $pay['etag'])">
                            <p class="mb-0">This class's own instructor pay is removed.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </div>
        @endif
    </div>
    <div class="card-body">
        @if ($payRefused !== null)
            <div data-testid="instructorPayRefused"><x-refusal :refusal="$payRefused" /></div>
        @endif
        <p class="mb-0" data-testid="payLine">{{ $pay['line'] }}</p>
        @if ($pay['fromCourse'])
            <p class="text-secondary mb-0" data-testid="payFromCourse">From the course.</p>
        @endif
        @if ($pay['shares'] !== [])
            <ul class="mb-0 mt-2" data-testid="payShares">
                @foreach ($pay['shares'] as $share)
                    <li>{{ $share->name }}: {{ $share->percent }}%</li>
                @endforeach
            </ul>
            @if ($pay['sharesEqual'])
                <p class="text-secondary mb-0" data-testid="payEqual">Equal parts</p>
            @endif
        @endif
    </div>
</section>
