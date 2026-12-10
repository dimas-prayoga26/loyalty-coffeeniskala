<x-layouts.admin title="Log aktivitas">
    <main class="mx-auto flex max-w-5xl flex-col gap-6 px-4 py-8">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold">Log aktivitas</h1>
                <p class="mt-1 text-sm text-espresso-600">Siapa mengubah apa, dari POS, dashboard, atau terminal.</p>
            </div>

            <form method="GET" action="{{ route('admin.activity.index') }}" class="flex items-center gap-2" data-auto-submit>
                <label for="source" class="text-sm text-espresso-600">Dari</label>
                <select
                    id="source"
                    name="source"
                    class="rounded-md border border-espresso-900/20 bg-white px-3 py-2 text-sm focus:border-rust-600 focus:outline-none focus:ring-2 focus:ring-rust-600/20"
                >
                    <option value="">Semua</option>
                    @foreach ($outlets as $outlet)
                        <option value="{{ $outlet->code }}" @selected($source === $outlet->code)>POS {{ $outlet->name }}</option>
                    @endforeach
                    <option value="dashboard" @selected($source === 'dashboard')>Dashboard</option>
                    <option value="terminal" @selected($source === 'terminal')>Terminal</option>
                </select>
                <noscript>
                    <button type="submit" class="rounded-md border border-espresso-900/15 bg-white px-3 py-2 text-sm font-medium">Tampilkan</button>
                </noscript>
            </form>
        </div>

        <div class="overflow-x-auto rounded-lg border border-espresso-900/10 bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-espresso-900/10 text-xs text-espresso-600">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium whitespace-nowrap">Waktu</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Oleh</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Aktivitas</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-espresso-900/10">
                    @forelse ($logs as $log)
                        <tr class="align-top">
                            <td class="px-4 py-3 whitespace-nowrap text-espresso-600 tabular-nums">
                                {{ $log->created_at?->translatedFormat('d M Y, H:i') }}
                            </td>
                            <td class="px-4 py-3">
                                @if ($log->actor_name)
                                    <p class="font-medium">{{ $log->actor_name }}</p>
                                    <p class="text-xs text-espresso-600">{{ $log->sourceLabel() }}</p>
                                @else
                                    <p class="font-medium">{{ $log->sourceLabel() }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <p>{{ $log->description }}</p>
                                @if ($log->changes)
                                    <ul class="mt-1 flex flex-col gap-0.5 text-xs text-espresso-600">
                                        @foreach ($log->changes as [$label, $before, $after])
                                            <li>{{ $label }}: <span class="line-through">{{ $before }}</span> → <span class="font-medium text-espresso-900">{{ $after }}</span></li>
                                        @endforeach
                                    </ul>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="px-4 py-6 text-center text-espresso-600">Belum ada aktivitas.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($logs->hasPages())
            <nav class="flex items-center justify-between text-sm" aria-label="Halaman log">
                <p class="text-espresso-600">Halaman {{ $logs->currentPage() }} dari {{ $logs->lastPage() }}</p>
                <div class="flex gap-2">
                    @if ($logs->onFirstPage())
                        <span class="rounded-md border border-espresso-900/10 px-3 py-1.5 text-espresso-600/50">Sebelumnya</span>
                    @else
                        <a href="{{ $logs->previousPageUrl() }}" class="rounded-md border border-espresso-900/15 bg-white px-3 py-1.5 font-medium hover:bg-espresso-900/5">Sebelumnya</a>
                    @endif
                    @if ($logs->hasMorePages())
                        <a href="{{ $logs->nextPageUrl() }}" class="rounded-md border border-espresso-900/15 bg-white px-3 py-1.5 font-medium hover:bg-espresso-900/5">Berikutnya</a>
                    @else
                        <span class="rounded-md border border-espresso-900/10 px-3 py-1.5 text-espresso-600/50">Berikutnya</span>
                    @endif
                </div>
            </nav>
        @endif
    </main>
</x-layouts.admin>
