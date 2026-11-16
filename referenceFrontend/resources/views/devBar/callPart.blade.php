{{--
    The headers and the body of a request or a response of a call opened from the development bar
    (devBar/call.blade.php). $part names the part, for the ids; $headers is its list of headers, masked;
    $body is its body (App\Support\Api\ApiCallBody), or null where it had none.
--}}
<h3 class="mh-devcall__subheading">Headers</h3>
@if ($headers === [])
    <p class="mh-devcall__none">No headers.</p>
@else
    <dl class="mh-devcall__headers" data-testid="{{ $part }}Headers">
        @foreach ($headers as $header)
            <div class="mh-devcall__header">
                <dt>{{ $header['name'] }}</dt>
                <dd>{{ $header['value'] }}</dd>
            </div>
        @endforeach
    </dl>
@endif
<h3 class="mh-devcall__subheading">Body</h3>
@if ($body === null || $body->isEmpty())
    <p class="mh-devcall__none">No body.</p>
@elseif (! $body->kept())
    <p class="mh-devcall__none" data-testid="{{ $part }}NotKept">This body is not kept, since it is not text that can be read here: {{ $body->type === '' ? 'no type given' : $body->type }}, {{ $body->bytes }} bytes.</p>
@else
    <p class="mh-devcall__fact">{{ $body->type === '' ? 'No type given' : $body->type }}, {{ $body->bytes }} bytes</p>
    <div class="mh-devcall__body">
        <button type="button" class="btn btn-sm mh-devcall__copy" data-mh-devbar-copy="{{ $part }}Body">Copy</button>
        <pre class="mh-devcall__text" id="{{ $part }}Body" data-testid="{{ $part }}Body"><code>{{ $body->shown() }}</code></pre>
    </div>
    @if ($body->cutBytes > 0)
        <p class="mh-devcall__note" data-testid="{{ $part }}Cut">Cut short: the last {{ $body->cutBytes }} bytes are not kept.</p>
    @endif
@endif
