<x-page title="Reset password">
    @foreach ($errors->all() as $error)
        <p class="error">{{ $error }}</p>
    @endforeach

    <form method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required>

        <label for="password">New password (at least 8 characters)</label>
        <input id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>

        <label for="password_confirmation">Repeat new password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>

        <button type="submit">Change password</button>
    </form>
</x-page>
