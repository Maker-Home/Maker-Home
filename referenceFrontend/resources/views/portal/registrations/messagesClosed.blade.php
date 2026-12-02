{{--
    The quiet line of a registration whose class's time for messages has passed (EVT-46): "Messages closed
    {day}." where $until is before now and the person may no longer write ($open false); nothing otherwise, a
    general event's and a registration that is not confirmed among them. The page draws Message the instructor
    itself where the person may write, naming the parts it redraws. Given $open and $until.
--}}
@use('App\Support\Portal\MessageThread')
@inject('messageMoments', 'App\Services\Admin\OrganizationTime')
@if (! $open && $until instanceof \DateTimeImmutable && $until <= new \DateTimeImmutable)
    <p class="mb-2 text-secondary" data-testid="messagesClosed">{{ MessageThread::closed($until, $messageMoments->zone()) }}</p>
@endif
