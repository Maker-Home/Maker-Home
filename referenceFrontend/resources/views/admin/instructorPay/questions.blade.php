{{--
    The Questions tab of the treasurer's page of instructor pay
    (App\Http\Controllers\Admin\InstructorPay\ShowQuestionedEarnings, INS-7): each line whose instructor's
    question waits for an answer ($listed, the latest question first as the server orders them, paged by
    the API's cursor). Each row is its own anchor (`earning-` and its id), so a queue's item leads to it:
    the instructor, leading to their admin page; the class, leading to its page; the amount with its sign;
    the status (EarningWords); the question in the instructor's words and when it was asked ($time); and
    Answer, which opens its form in a modal (admin.instructorPay.answer), carrying the page of the list
    shown ($cursor) so its Send comes back to it. Answer is drawn disabled, with the kit's sentence, for a
    person who may not manage instructor pay ($mayManage). The list is the part #questionsList, which
    Answer and the pager redraw in place; an answered line leaves it.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
<x-layouts.admin :title="\App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs::TITLE">
    @include('admin.instructorPay.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-card title="Questions" id="questionsTitle" part="questionsList" flush testid="questions">
            @if ($listed->items === [])
                <x-empty icon="inbox" testid="noQuestions">No question waits for an answer.</x-empty>
            @else
                <x-table label="Questions from instructors" :headings="['Instructor', 'Class', 'Amount', 'Status', 'Question', 'Actions']" actions>
                    @foreach ($listed->items as $line)
                        <tr id="earning-{{ $line->id }}" data-testid="questionRow">
                            <td><a href="{{ route('admin.people.show', ['personId' => $line->instructor->id]) }}" data-testid="instructor">{{ $line->instructor->name }}</a></td>
                            <td><a href="{{ route('admin.events.show', ['eventId' => $line->event->id]) }}" data-testid="questionClass">{{ $line->event->title }}</a></td>
                            <td data-testid="earningAmount">{{ EarningWords::amount($line) }}</td>
                            <td data-testid="earningStatus">{{ EarningWords::status($line) }}</td>
                            <td data-testid="question">
                                @if ($line->question !== null)
                                    <span class="d-block">{{ $line->question->note }}</span>
                                    <span class="d-block text-secondary" data-testid="askedAt">Asked {{ $time->show($line->question->askedAt) }}</span>
                                @endif
                            </td>
                            <td>
                                <x-permitted-action :when="$mayManage" label="Answer" testid="answer" small>
                                    <a class="btn btn-sm btn-primary" href="{{ route('admin.instructorPay.answerForm', array_filter(['eventId' => $line->event->id, 'instructorEarningId' => $line->id, 'cursor' => $cursor])) }}" data-mh-modal data-mh-target="questionsList" data-testid="answer">Answer<span class="visually-hidden"> {{ $line->instructor->name }}</span></a>
                                </x-permitted-action>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="questionsList" :cursor="$listed->nextCursor" :filters="[]" label="Pages of the questions" footer />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
