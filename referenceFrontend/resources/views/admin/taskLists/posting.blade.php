{{--
    What a task list sends to chat, in words ($mode, the API's PostingMode or the text a newer server sent).
    With $short, the answer alone, for a choice under the question "What it sends to chat".
--}}
@php
    $postingValue = $mode instanceof \BackedEnum ? (string) $mode->value : (string) $mode;
    $postingShort = isset($short) && $short === true;
@endphp
@if ($postingShort)
{{ match ($postingValue) { 'none' => 'Nothing', 'dailySummary' => 'A daily summary', 'eachItem' => 'Each new task', 'alertDestination' => 'Each new task, to the alerts channel', default => 'In a way this page does not know' } }}
@else
{{ match ($postingValue) { 'none' => 'Sends nothing to chat', 'dailySummary' => 'Sends a daily summary to chat', 'eachItem' => 'Sends each new task to chat', 'alertDestination' => 'Sends each new task to the alerts channel', default => 'Sends to chat in a way this page does not know' } }}
@endif
