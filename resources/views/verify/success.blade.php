<x-layouts.app title="Kartu Stamp Saya" noindex>
    <main class="mx-auto w-full max-w-md px-3 py-10 sm:px-4 sm:py-16">
        <x-brand.header />

        <div class="mt-9">
            <h1 class="font-serif text-2xl font-bold">Halo, {{ $customerName ?: 'Pelanggan Niskala' }}</h1>
            <p class="mt-1.5 text-sm text-espresso-600 dark:text-cream-200/70">
                {{ $locked ? 'Kartu stamp Anda terbuka setelah PIN diganti.' : 'Ini kartu stamp Anda.' }}
            </p>
            @if (session('status'))
                <p class="page-note mt-4" role="status">{{ session('status') }}</p>
            @endif
            @if ($cardExpired)
                <p class="page-note mt-4">
                    Masa berlaku kartu ini sudah habis. Stamp mulai lagi dari 0 di order berikutnya.
                </p>
            @endif
        </div>

        @if ($locked)
            {{-- Still the first PIN: the print on the card is blurred and a
                 slip on top asks for a new PIN. The controller sends no
                 stamp dates for this view. --}}
            <div class="pin-gate mt-6">
                <div class="pin-gate__behind" aria-hidden="true" inert>
                    @if ($card)
                        @include('loyalty.customer-card', ['card' => $card])
                    @endif
                </div>

                <form
                    method="POST"
                    action="{{ route('verify.pin', $customerCode) }}"
                    novalidate
                    class="paper-card verify-card pin-gate__form"
                    aria-labelledby="pin-title"
                >
                    @csrf

                    <div class="paper-card__frame">
                        <h2 id="pin-title" class="verify-card__title">Ganti PIN dulu</h2>

                        <div class="pin-gate__fields">
                            <div>
                                <label for="new_pin" class="verify-card__label">PIN baru</label>
                                <input
                                    id="new_pin"
                                    name="new_pin"
                                    type="password"
                                    inputmode="numeric"
                                    pattern="[0-9]*"
                                    autocomplete="new-password"
                                    placeholder="4 angka"
                                    maxlength="4"
                                    required
                                    class="verify-card__input verify-card__input--pin"
                                    data-pin-input
                                    @error('new_pin') aria-invalid="true" aria-describedby="new-pin-error" @enderror
                                >
                            </div>
                            <div>
                                <label for="new_pin_confirmation" class="verify-card__label">Ulangi PIN baru</label>
                                <input
                                    id="new_pin_confirmation"
                                    name="new_pin_confirmation"
                                    type="password"
                                    inputmode="numeric"
                                    pattern="[0-9]*"
                                    autocomplete="new-password"
                                    placeholder="4 angka"
                                    maxlength="4"
                                    required
                                    class="verify-card__input verify-card__input--pin"
                                    data-pin-input
                                    @error('new_pin') aria-invalid="true" aria-describedby="new-pin-error" @enderror
                                >
                            </div>
                        </div>
                        @error('new_pin')
                            <p id="new-pin-error" class="verify-card__error" role="alert">{{ $message }}</p>
                        @enderror

                        <button type="submit" class="verify-card__submit mt-6">Simpan PIN dan buka kartu</button>
                    </div>
                </form>
            </div>
        @elseif ($card)
            <div class="mt-6">
                @if ($cardCount > 1)
                    <nav aria-label="Riwayat kartu" class="mb-3 flex items-center justify-between gap-3">
                        <span class="font-serif font-bold">{{ $isHistory ? 'Riwayat kartu' : 'Kartu saya' }}</span>
                        <div class="flex items-center gap-2">
                            <a @if ($previousNumber) href="{{ route('verify.success', ['customerCode' => $customerCode, 'kartu' => $previousNumber]) }}" @else aria-disabled="true" @endif
                                class="card-nav-arrow" aria-label="Kartu sebelumnya" title="Kartu sebelumnya">
                                <span aria-hidden="true">‹</span>
                            </a>
                            <span class="text-sm tabular-nums" aria-label="Kartu {{ $cardPosition }} dari {{ $cardCount }}">{{ $cardPosition }} / {{ $cardCount }}</span>
                            <a @if ($nextNumber) href="{{ route('verify.success', ['customerCode' => $customerCode, 'kartu' => $nextNumber]) }}" @else aria-disabled="true" @endif
                                class="card-nav-arrow" aria-label="Kartu berikutnya" title="Kartu berikutnya">
                                <span aria-hidden="true">›</span>
                            </a>
                        </div>
                    </nav>
                @endif
                @include('loyalty.customer-card', ['card' => $card])
            </div>
        @endif

        <p class="mt-8 flex flex-wrap justify-center gap-x-6 gap-y-3 text-center text-sm">
            {{-- The first PIN is changed in the slip on the card above. --}}
            @unless ($locked)
                <a
                    href="{{ route('verify.pin.edit', $customerCode) }}"
                    class="font-medium text-rust-600 underline decoration-rust-600/40 underline-offset-4 hover:decoration-rust-600 dark:text-cream-200 dark:decoration-cream-200/40 dark:hover:decoration-cream-200"
                >
                    Ganti PIN
                </a>
            @endunless
            <a
                href="{{ route('verify.create') }}"
                class="font-medium text-rust-600 underline decoration-rust-600/40 underline-offset-4 hover:decoration-rust-600 dark:text-cream-200 dark:decoration-cream-200/40 dark:hover:decoration-cream-200"
            >
                Bukan Anda? Cek nomor lain
            </a>
        </p>
    </main>
</x-layouts.app>
