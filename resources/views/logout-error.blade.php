<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign-out request not valid · BulSU</title>
    @include('partials.style')
</head>
<body>
<main class="card" aria-labelledby="title">
    <p class="org">Bulacan State University</p>
    <h1 id="title">Can't sign you out from here</h1>
    <p class="alert error" role="alert">This sign-out request isn't valid.</p>
    @if ($username)
        <p class="lead">You're still signed in as <strong>{{ $username }}</strong>.</p>
        <form method="post" action="{{ url('/logout') }}">
            @csrf
            <button type="submit" class="secondary">Sign out</button>
        </form>
    @else
        <p class="lead">Nobody is signed in on this browser.</p>
        <p class="hint"><a href="{{ url('/login') }}">Go to the sign-in page</a></p>
    @endif
</main>
</body>
</html>
