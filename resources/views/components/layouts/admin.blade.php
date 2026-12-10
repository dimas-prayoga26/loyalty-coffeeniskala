@props(['title' => null])

{{-- The loyalty dashboard (/admin): light only, not indexed. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="light">
        <meta name="robots" content="noindex, nofollow">

        <title>{{ $title ? $title.' · ' : '' }}Dashboard Loyalty</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32 48x48">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/admin.js'])
    </head>
    <body class="min-h-screen bg-cream-50 font-sans text-espresso-900 antialiased">
        @auth
            <header class="border-b border-espresso-900/10 bg-white">
                <div class="mx-auto flex max-w-5xl items-center gap-6 px-4 py-3">
                    <a href="{{ route('admin.home') }}" class="flex items-center gap-2 text-rust-600">
                        <x-brand.logo class="size-7" />
                        <span class="font-display text-base tracking-[0.2em]">NISKALA</span>
                        <span class="text-sm text-espresso-600">Loyalty</span>
                    </a>

                    <nav class="flex gap-1 text-sm font-medium">
                        <a
                            href="{{ route('admin.outlets.index') }}"
                            @class([
                                'rounded-md px-3 py-1.5',
                                'bg-rust-600/10 text-rust-700' => request()->routeIs('admin.outlets.*'),
                                'text-espresso-600 hover:bg-espresso-900/5' => ! request()->routeIs('admin.outlets.*'),
                            ])
                        >Outlet</a>
                        <a
                            href="{{ route('admin.activity.index') }}"
                            @class([
                                'rounded-md px-3 py-1.5',
                                'bg-rust-600/10 text-rust-700' => request()->routeIs('admin.activity.*'),
                                'text-espresso-600 hover:bg-espresso-900/5' => ! request()->routeIs('admin.activity.*'),
                            ])
                        >Log aktivitas</a>
                    </nav>

                    <div class="ml-auto flex items-center gap-3 text-sm">
                        <span class="hidden text-espresso-600 sm:inline">{{ auth()->user()->name }}</span>
                        <form method="POST" action="{{ route('admin.logout') }}">
                            @csrf
                            <button type="submit" class="rounded-md border border-espresso-900/15 px-3 py-1.5 font-medium hover:bg-espresso-900/5">
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </header>
        @endauth

        {{ $slot }}

        {{-- One confirmation for every form with data-confirm (resources/js/admin.js). --}}
        <dialog data-confirm-dialog class="m-auto w-full max-w-sm rounded-xl bg-white p-0 text-espresso-900 shadow-xl backdrop:bg-espresso-950/40">
            <form method="dialog" class="flex flex-col gap-4 p-5">
                <p class="text-base font-semibold" data-confirm-title></p>
                <p class="text-sm text-espresso-600" data-confirm-text></p>
                <div class="flex justify-end gap-2">
                    <button value="cancel" class="rounded-md border border-espresso-900/15 px-3 py-1.5 text-sm font-medium hover:bg-espresso-900/5">
                        Batal
                    </button>
                    <button value="ok" data-confirm-ok class="rounded-md bg-rust-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-rust-700"></button>
                </div>
            </form>
        </dialog>
    </body>
</html>
