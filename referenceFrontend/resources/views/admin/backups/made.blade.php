{{--
    One backup that was made, as the API gives it (App\ApiClient\LastGoodBackup): $made, and $when, the
    words for the moment it was made. The size is shown in units a person reads.
--}}
@php
    $bytes = $made->sizeBytes;
    $size = \App\Support\Admin\SystemWords::size($bytes);
@endphp
<dl class="mb-0">
    <dt>{{ $when }}</dt>
    <dd><x-moment :at="$made->finishedAt" /></dd>
    <dt>Size</dt>
    <dd title="{{ \App\Support\Admin\SystemWords::number($bytes) }} bytes">{{ $size }}</dd>
    <dt>Sent to</dt>
    <dd>{{ $made->destination }}</dd>
    <dt>File</dt>
    <dd class="mb-0 text-break">{{ $made->location }}</dd>
</dl>
