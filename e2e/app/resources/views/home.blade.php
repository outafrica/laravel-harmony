<!doctype html><title>Home</title><h1>Home</h1><p>Rendered by PHP</p>
<p id=user>{{ auth()->user()?->email ?? 'guest' }}</p><p id=note>{{ session('note') }}</p><p id=status>{{ session('status') }}</p><p id=error>{{ $errors->first('email') }}</p>
<form>@csrf</form><a href="/payments">Payments</a> <a href="/blog">Blog</a>
