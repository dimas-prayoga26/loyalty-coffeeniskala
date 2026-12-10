@php
    $input = 'rounded-md border border-espresso-900/20 bg-white px-3 py-2 text-sm focus:border-rust-600 focus:outline-none focus:ring-2 focus:ring-rust-600/20';
    $button = 'rounded-md border border-espresso-900/15 bg-white px-2.5 py-1 text-xs font-medium hover:bg-espresso-900/5';
@endphp

<x-layouts.admin title="Outlet">
    <main class="mx-auto flex max-w-5xl flex-col gap-6 px-4 py-8">
        <div>
            <h1 class="text-xl font-semibold">Outlet</h1>
            <p class="mt-1 text-sm text-espresso-600">
                POS outlet pusat mengatur aturan dan hadiah Stamp Card. Cabang hanya melihat.
            </p>
        </div>

        @if (session('status'))
            <p class="rounded-lg border border-stamp-green/25 bg-stamp-green/10 px-4 py-3 text-sm text-stamp-green" role="status">
                {{ session('status') }}
            </p>
        @endif

        @error('outlet')
            <p class="rounded-lg border border-stamp-red/25 bg-stamp-red/10 px-4 py-3 text-sm text-stamp-red" role="alert">{{ $message }}</p>
        @enderror

        @if ($newToken = session('newToken'))
            <section class="flex flex-col gap-2 rounded-lg border border-rust-600/30 bg-white p-4" aria-labelledby="token-title">
                <h2 id="token-title" class="text-sm font-semibold">Token API {{ $newToken['outlet'] }}</h2>
                <p class="text-sm text-espresso-600">
                    Hanya ditampilkan sekali. Isi di POS outlet ini: Pengaturan → API → Loyalty.
                </p>
                <div class="flex gap-2">
                    <input
                        id="new-token"
                        type="text"
                        readonly
                        value="{{ $newToken['token'] }}"
                        class="{{ $input }} min-w-0 flex-1 font-mono text-xs"
                        aria-label="Token API"
                    >
                    <button type="button" data-copy="#new-token" class="rounded-md bg-rust-600 px-3 py-2 text-sm font-medium text-white hover:bg-rust-700">
                        Salin
                    </button>
                </div>
            </section>
        @endif

        <div class="overflow-x-auto rounded-lg border border-espresso-900/10 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-espresso-900/10 text-xs text-espresso-600">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Outlet</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Peran</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-medium">Stamp</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-medium">Penukaran</th>
                        <th scope="col" class="px-4 py-2.5"><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-espresso-900/10">
                    @forelse ($outlets as $outlet)
                        <tr @class(['align-top', 'text-espresso-600' => ! $outlet->is_active])>
                            <td class="px-4 py-3">
                                <p class="font-medium text-espresso-900">{{ $outlet->name }}</p>
                                <p class="font-mono text-xs text-espresso-600">{{ $outlet->code }}</p>
                                <details class="mt-1 text-xs">
                                    <summary class="cursor-pointer text-espresso-600 hover:text-espresso-900">Ubah nama</summary>
                                    <form method="POST" action="{{ route('admin.outlets.update', $outlet) }}" class="mt-2 flex gap-2">
                                        @csrf
                                        @method('PATCH')
                                        <input name="name" value="{{ $outlet->name }}" required maxlength="100" class="{{ $input }} py-1 text-xs" aria-label="Nama outlet {{ $outlet->code }}">
                                        <button type="submit" class="{{ $button }}">Simpan</button>
                                    </form>
                                </details>
                            </td>
                            <td class="px-4 py-3">
                                @if ($outlet->is_hq)
                                    <span class="rounded-full bg-rust-600 px-2 py-0.5 text-xs font-medium text-white">Pusat</span>
                                @else
                                    <span class="rounded-full bg-espresso-900/10 px-2 py-0.5 text-xs font-medium text-espresso-700">Cabang</span>
                                @endif
                            </td>
                            {{-- Terhubung: its POS called with the token it has now in the last minutes; Terputus: it did before, not lately. --}}
                            <td class="px-4 py-3 whitespace-nowrap">
                                @if (! $outlet->is_active)
                                    Nonaktif
                                @elseif ($outlet->isConnected())
                                    Aktif - <span class="font-medium text-stamp-green" title="Terakhir dipakai POS {{ $outlet->token_last_used_at->locale('id')->diffForHumans() }}">Terhubung</span>
                                @elseif ($outlet->token_last_used_at)
                                    Aktif - <span class="font-medium text-stamp-red" title="POS outlet ini tidak memanggil lebih dari {{ \App\Models\LoyaltyOutlet::CONNECTED_WITHIN_MINUTES }} menit">Terputus</span>
                                    <span class="block text-xs text-espresso-600">Terakhir {{ $outlet->token_last_used_at->locale('id')->diffForHumans() }}</span>
                                @else
                                    Aktif - <span class="font-medium text-stamp-red" title="Token belum dipakai POS outlet ini">Belum terhubung</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ number_format($outlet->stamps_count, 0, ',', '.') }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ number_format($outlet->redemptions_count, 0, ',', '.') }}</td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap justify-end gap-1.5">
                                    @if (! $outlet->is_hq && $outlet->is_active)
                                        <form
                                            method="POST"
                                            action="{{ route('admin.outlets.update', $outlet) }}"
                                            data-confirm="Jadikan {{ $outlet->name }} outlet pusat?"
                                            data-confirm-text="POS {{ $outlet->name }} yang akan mengatur Stamp Card. Pusat sekarang jadi cabang."
                                            data-confirm-ok="Jadikan pusat"
                                        >
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="hq" value="1">
                                            <button type="submit" class="{{ $button }}">Jadikan pusat</button>
                                        </form>
                                    @endif

                                    <form
                                        method="POST"
                                        action="{{ route('admin.outlets.token.store', $outlet) }}"
                                        data-confirm="Buat token baru untuk {{ $outlet->name }}?"
                                        data-confirm-text="Token lama langsung tidak berlaku. POS outlet ini harus diisi token baru."
                                        data-confirm-ok="Buat token"
                                    >
                                        @csrf
                                        <button type="submit" class="{{ $button }}">Token baru</button>
                                    </form>

                                    @if ($outlet->is_active)
                                        @unless ($outlet->is_hq)
                                            <form
                                                method="POST"
                                                action="{{ route('admin.outlets.update', $outlet) }}"
                                                data-confirm="Nonaktifkan {{ $outlet->name }}?"
                                                data-confirm-text="POS outlet ini tidak bisa memberi stamp atau menukar hadiah sampai diaktifkan lagi."
                                                data-confirm-ok="Nonaktifkan"
                                            >
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="active" value="0">
                                                <button type="submit" class="rounded-md bg-stamp-red px-2.5 py-1 text-xs font-medium text-white hover:bg-rust-800">
                                                    Nonaktifkan
                                                </button>
                                            </form>
                                        @endunless
                                    @else
                                        <form method="POST" action="{{ route('admin.outlets.update', $outlet) }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="active" value="1">
                                            <button type="submit" class="{{ $button }}">Aktifkan</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-6 text-center text-espresso-600">
                                Belum ada outlet. Outlet pertama jadi pusat.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <section class="rounded-lg border border-espresso-900/10 bg-white p-4" aria-labelledby="add-title">
            <h2 id="add-title" class="text-sm font-semibold">Tambah outlet</h2>
            <form method="POST" action="{{ route('admin.outlets.store') }}" class="mt-3 flex flex-wrap items-start gap-3">
                @csrf
                <div class="flex flex-col gap-1">
                    <label for="code" class="text-xs font-medium text-espresso-600">Kode</label>
                    <input
                        id="code"
                        name="code"
                        value="{{ old('code') }}"
                        required
                        maxlength="20"
                        placeholder="VOKASI"
                        class="{{ $input }} w-36 uppercase"
                        @error('code') aria-invalid="true" aria-describedby="code-error" @enderror
                    >
                    @error('code')
                        <p id="code-error" class="max-w-36 text-xs text-stamp-red" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex min-w-48 flex-1 flex-col gap-1">
                    <label for="name" class="text-xs font-medium text-espresso-600">Nama</label>
                    <input
                        id="name"
                        name="name"
                        value="{{ old('name') }}"
                        required
                        maxlength="100"
                        placeholder="Niskala Vokasi"
                        class="{{ $input }}"
                        @error('name') aria-invalid="true" aria-describedby="name-error" @enderror
                    >
                    @error('name')
                        <p id="name-error" class="text-xs text-stamp-red" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit" class="mt-5 rounded-md bg-rust-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rust-700">
                    Tambah
                </button>
            </form>
        </section>
    </main>
</x-layouts.admin>
