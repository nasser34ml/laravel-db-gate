<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>DB Gate</title>
<style>
:root { color-scheme: light dark; --line: color-mix(in srgb, currentColor 18%, transparent); }
* { box-sizing: border-box; }
body { font: 15px/1.5 system-ui, sans-serif; max-width: 1100px; margin: 0 auto; padding: 24px 16px 64px; }
header { display: flex; gap: 20px; align-items: baseline; margin-bottom: 24px; }
h1 { font-size: 20px; margin: 0; } h2 { font-size: 16px; margin: 32px 0 8px; }
.scroll { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; } th, td { text-align: left; padding: 8px 12px 8px 0; border-bottom: 1px solid var(--line); vertical-align: top; }
th { font-weight: 600; font-size: 13px; }
form.fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; align-items: end; }
label { display: block; font-size: 13px; } .wide { grid-column: 1 / -1; }
input, select, button { font: inherit; width: 100%; padding: 8px; margin-top: 4px; }
button { cursor: pointer; } td button, header button { width: auto; padding: 4px 10px; margin: 0; }
pre { white-space: pre-wrap; overflow-wrap: anywhere; border: 1px solid var(--line); padding: 12px; }
.note { border-left: 3px solid #2a7; padding: 8px 12px; } .error { border-left: 3px solid #c33; padding: 8px 12px; }
small { opacity: .75; }
</style>
</head>
<body>
<header>
    <h1>DB Gate</h1>
    @auth
    <a href="{{ route('db-gate.console') }}">Investigations</a>
    @can('db-gate.review')<a href="{{ route('db-gate.calls') }}">Recorded calls</a>@endcan
    @if (Route::has('db-gate.logout'))<form method="post" action="{{ route('db-gate.logout') }}">@csrf<button>Sign out</button></form>@endif
    @endauth
</header>
@if (session('status'))<p class="note">{{ session('status') }}</p>@endif
@foreach ($errors->all() as $error)<p class="error" role="alert">{{ $error }}</p>@endforeach
@yield('content')
</body>
</html>
