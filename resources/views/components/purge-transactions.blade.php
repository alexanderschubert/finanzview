@props(['action', 'name', 'count', 'note' => null])

{{-- Gefahrenbereich: alle Buchungen endgültig löschen, Bestätigung durch Tippen des Namens. --}}
<section class="fv-card p-5 sm:p-6 ring-1 ring-red-500/30">
    <h2 class="text-sm font-semibold text-red-700 dark:text-red-300">Alle Buchungen löschen</h2>

    <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">
        @if ($count > 0)
            Löscht <strong>{{ number_format($count, 0, ',', '.') }} {{ $count === 1 ? 'Buchung' : 'Buchungen' }}</strong> von „{{ $name }}“ endgültig, auch schon gelöschte.
            Das lässt sich nicht rückgängig machen. Danach kannst du die Umsätze neu importieren.
        @else
            Zu „{{ $name }}“ gibt es keine Buchungen.
        @endif
    </p>

    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
        Startsaldo, Konto selbst und Buchungen anderer Konten bleiben erhalten.
        @if ($note) {{ $note }} @endif
    </p>

    @if ($count > 0)
        <form method="POST" action="{{ $action }}" class="mt-4 flex flex-wrap items-end gap-2"
            onsubmit="return confirm('Wirklich alle {{ $count }} Buchungen von „{{ addslashes($name) }}“ endgültig löschen?');">
            @csrf
            <label class="text-xs text-slate-500 dark:text-slate-400">
                Zur Bestätigung den Namen „{{ $name }}“ eintippen
                <input name="confirm" type="text" autocomplete="off" required class="fv-input mt-1 block w-64" placeholder="{{ $name }}">
            </label>
            <button type="submit" class="fv-btn text-sm py-2.5 bg-red-600 text-white hover:bg-red-700">
                <x-icon name="trash" class="w-4 h-4" />
                Alle Buchungen löschen
            </button>
            @error('confirm')
                <p class="w-full text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        </form>
    @endif
</section>
