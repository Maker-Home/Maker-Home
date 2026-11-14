{{--
    Registering a passkey or security key (docs/design.md SEC-2, D117): the registration's options are
    in the form's data-options attribute, for the pages' one script, which asks the browser to make the
    credential, puts it in the form and sends it. With scripts off, the form says that a passkey needs
    them.
--}}
@extends('signIn.layout')

@section('title', 'Register a passkey or security key')

@section('content')
    <p>Give it a name, then press the button and follow what your browser asks.</p>
    <form method="post" action="/signIn/security/secondFactor/passkey/register" data-passkey="create" data-options="{{ $options }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <input type="hidden" name="setUp" value="{{ $setUp }}">
        <input type="hidden" name="answer" value="">
        <p>
            <label for="passkey-name">What to call it, such as the device or key</label>
            <input id="passkey-name" name="name" type="text" required maxlength="100" value="{{ old('name') }}">
        </p>
        <p role="alert" data-passkey-problem hidden></p>
        <noscript><p data-testid="passkey-needs-script">A passkey or security key needs scripts switched on in this browser. An authenticator app can be set up without them.</p></noscript>
        <p><button type="submit">Register it</button></p>
    </form>
    <p><a href="/signIn/security/secondFactor">Not now</a></p>
    <script src="{{ $script }}" defer></script>
@endsection
