@extends('layouts.auth')

@section('title', 'Sign in')

@section('content')
    <div class="row justify-content-center">
        <div class="col-12 col-sm-9 col-md-6 col-lg-5">
            <section class="card shadow-sm">
                <div class="card-body p-4 p-md-5">
                    <h1 class="h3 mb-4">Sign in to Subscription Billing</h1>
                    <form method="post" action="{{ route('login.store') }}">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="email">Email address</label>
                            <input class="form-control @error('email') is-invalid @enderror" type="email"
                                   id="email" name="email" value="{{ old('email') }}" autocomplete="username"
                                   @error('email') aria-invalid="true" aria-describedby="email-error" @enderror
                                   required autofocus>
                            @error('email')
                                <p class="invalid-feedback mb-0" id="email-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="password">Password</label>
                            <input class="form-control @error('password') is-invalid @enderror" type="password"
                                   id="password" name="password" autocomplete="current-password"
                                   @error('password') aria-invalid="true" aria-describedby="password-error" @enderror
                                   required>
                            @error('password')
                                <p class="invalid-feedback mb-0" id="password-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="form-check mb-4">
                            <input class="form-check-input" type="checkbox" id="remember" name="remember" value="1"
                                   @checked(old('remember'))>
                            <label class="form-check-label" for="remember">Remember me on this device</label>
                        </div>
                        <button class="btn btn-primary w-100" type="submit">Sign in</button>
                    </form>
                </div>
            </section>
        </div>
    </div>
@endsection
