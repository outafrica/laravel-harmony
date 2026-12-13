<!doctype html><title>Shop</title><h1>Shop</h1><p>Rendered by PHP</p>
<p id=user>{{ auth()->user()?->email ?? 'guest' }}</p><p id=note>{{ session('note') }}</p><p id=status>{{ session('status') }}</p><p id=error>{{ $errors->first('email') }}</p>
<form>@csrf</form><a href="/">Home</a>
