<!doctype html>
<html lang="en">
<head>
@include('consignor_portal._head')
<title>Consignor login · Nivessa</title>
</head>
<body>
<div class="wrap" style="max-width:420px;padding-top:60px;">
  <div class="brand">Nivessa</div>
  <h1>Consignor login</h1>
  <p class="sub">See which of your items sold and what we owe you.</p>
  <form class="card" method="POST" action="{{ url('/consignor/login') }}">
    {{ csrf_field() }}
    @if($error)<div class="err">{{ $error }}</div>@endif
    <label class="muted" for="u">Username</label>
    <input id="u" name="username" autocomplete="username" autocapitalize="none" required autofocus>
    <label class="muted" for="p">Password</label>
    <input id="p" name="password" type="password" autocomplete="current-password" required>
    <button type="submit" style="width:100%;">Log in</button>
  </form>
</div>
</body>
</html>
