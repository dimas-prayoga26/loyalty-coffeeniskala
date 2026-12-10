<x-layouts.admin title="Masuk">
    <main class="mx-auto flex min-h-screen w-full max-w-sm flex-col justify-center px-4 py-10">
        <div class="flex items-center justify-center gap-2.5 text-rust-600">
            <x-brand.logo class="size-8" />
            <p class="font-display text-lg leading-none tracking-[0.2em]">NISKALA</p>
        </div>

        <form method="POST" action="{{ route('admin.login.store') }}" class="mt-8 flex flex-col gap-4 rounded-xl border border-espresso-900/10 bg-white p-6 shadow-sm">
            @csrf

            <h1 class="text-lg font-semibold">Dashboard Loyalty</h1>

            <div class="flex flex-col gap-1.5">
                <label for="email" class="text-sm font-medium">Email</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    autocomplete="username"
                    required
                    autofocus
                    value="{{ old('email') }}"
                    class="rounded-md border border-espresso-900/20 px-3 py-2 text-sm focus:border-rust-600 focus:outline-none focus:ring-2 focus:ring-rust-600/20"
                    @error('email') aria-invalid="true" aria-describedby="email-error" @enderror
                >
                @error('email')
                    <p id="email-error" class="text-sm text-stamp-red" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="password" class="text-sm font-medium">Password</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    autocomplete="current-password"
                    required
                    class="rounded-md border border-espresso-900/20 px-3 py-2 text-sm focus:border-rust-600 focus:outline-none focus:ring-2 focus:ring-rust-600/20"
                    @error('password') aria-invalid="true" aria-describedby="password-error" @enderror
                >
                @error('password')
                    <p id="password-error" class="text-sm text-stamp-red" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <label class="flex items-center gap-2 text-sm text-espresso-600">
                <input type="checkbox" name="remember" value="1" class="size-4 accent-rust-600">
                Ingat saya
            </label>

            <button type="submit" class="rounded-md bg-rust-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rust-700">
                Masuk
            </button>
        </form>
    </main>
</x-layouts.admin>
