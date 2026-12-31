@extends('db-gate::layout')
@section('content')
<h2>Sign in</h2>
<form class="fields" method="post" action="{{ route('db-gate.login') }}">
    @csrf
    <label>Email <input name="email" type="email" required autofocus autocomplete="username" value="{{ old('email') }}"></label>
    <label>Password <input name="password" type="password" required autocomplete="current-password"></label>
    <label>2FA code <small>if you use 2FA</small> <input name="code" inputmode="numeric" autocomplete="one-time-code"></label>
    <button>Sign in</button>
</form>
@endsection
