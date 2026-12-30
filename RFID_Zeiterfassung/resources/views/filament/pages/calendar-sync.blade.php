@php use App\Services\CalendarSync\SyncRow; use App\Models\UserLog; @endphp
<x-filament-panels::page>
    {{ $this->form }}

    {{-- Wie der Nachweis: Inline-`style` statt Tailwind-Utilities. Filaments
         kompiliertes CSS kennt `grid-cols-*` und Konsorten nicht, solange kein
         eigenes Theme gebaut ist — die Klassen blieben wirkungslos und die
         Gegenüberstellung fiele untereinander, womit sie ihren Zweck verlöre.
         Farben sind hell/dunkel-invariant über rgba gewählt. --}}

    <x-filament::section>
        <x-slot name="heading">Wie dieser Abgleich zu lesen ist</x-slot>
        <div style="font-size:.875rem;line-height:1.6">
            <p><strong>Links steht die Zeiterfassung, rechts der Google Kalender.</strong>
                Nichts wird von selbst geschrieben: je Zeile wählen Sie die Richtung, und
                erst „Ausgewähltes übernehmen" führt es aus.</p>
            <p style="margin-top:.5rem">Die Zeiterfassung ist der <strong>führende Beleg</strong> für
                Arbeitszeit. Eine Übernahme nach links verändert deshalb einen Nachweis — sie
                landet mit Grund und Termin-Nummer im Änderungsprotokoll. Aus einem fehlenden
                Termin folgt <strong>nie</strong> das Löschen einer Stempelung; diese Richtung
                wird gar nicht erst angeboten.</p>
            <p style="margin-top:.5rem">Zeilen mit dem Hinweis <em>unsicher</em> sind nur über
                gleichen Tag und überschneidende Zeiten geraten — es gibt keinen Verweis, der
                die Zuordnung bestätigt. Vor dem Übernehmen prüfen.</p>
        </div>
    </x-filament::section>

    @if ($this->loadNote)
        <x-filament::section>
            <div style="font-size:.875rem">{{ $this->loadNote }}</div>
        </x-filament::section>
    @endif

    @php $rows = $this->visibleRows(); @endphp

    @if (! $this->compared)
        <x-filament::section>
            <div style="font-size:.875rem">
                Zeitraum und Mitarbeiter wählen, dann oben auf <strong>Vergleichen</strong>.
            </div>
        </x-filament::section>
    @elseif ($rows === [])
        <x-filament::section>
            <div style="font-size:.875rem">
                Keine Zeilen anzuzeigen. Entweder stimmen beide Seiten überein (dann hilft der
                Schalter <em>Übereinstimmungen mitzeigen</em>), oder im Zeitraum gibt es weder
                Stempelungen noch Termine.
            </div>
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">{{ count($rows) }} Zeile(n)</x-slot>

            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:.8125rem">
                    <thead>
                        <tr style="text-align:left;border-bottom:1px solid rgba(128,128,128,.35)">
                            <th style="padding:.5rem .5rem;white-space:nowrap">Mitarbeiter</th>
                            <th style="padding:.5rem .5rem">Zeiterfassung</th>
                            <th style="padding:.5rem .5rem">Abweichung</th>
                            <th style="padding:.5rem .5rem;white-space:nowrap">Richtung</th>
                            <th style="padding:.5rem .5rem">Google Kalender</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $allowed = $this->allowedFor($row);
                                $done = $this->applied[$row['key']] ?? false;
                                // Nur wo wirklich geraten wurde: bei einer leeren
                                // Seite ist nichts zugeordnet, also auch nichts
                                // unsicher zugeordnet.
                                $uncertain = $row['match'] === SyncRow::MATCH_HEURISTIC;
                                $event = $row['event'];
                                $fmt = fn (?string $iso) => $iso
                                    ? \Carbon\Carbon::parse($iso)->format('d.m.Y H:i')
                                    : null;
                                $time = fn (?string $iso) => $iso
                                    ? \Carbon\Carbon::parse($iso)->format('H:i')
                                    : null;
                                $diffColor = match ($row['diff']) {
                                    SyncRow::DIFF_IN_SYNC => '#0ca30c',
                                    SyncRow::DIFF_TIME => '#d07b1a',
                                    SyncRow::DIFF_EVENT_UNRESOLVED => '#6b7280',
                                    default => '#d03b3b',
                                };
                            @endphp
                            <tr style="border-bottom:1px solid rgba(128,128,128,.2);{{ $done ? 'opacity:.5' : '' }}">
                                <td style="padding:.5rem;vertical-align:top;white-space:nowrap">
                                    {{ $row['employee_name'] }}
                                </td>

                                {{-- Links: der Stand der Zeiterfassung --}}
                                <td style="padding:.5rem;vertical-align:top">
                                    @if ($row['log_start'])
                                        <div style="font-variant-numeric:tabular-nums">
                                            {{ $fmt($row['log_start']) }}
                                            @if ($row['log_end'])
                                                – {{ $time($row['log_end']) }}
                                            @else
                                                <em style="opacity:.7">– offen</em>
                                            @endif
                                        </div>
                                        <div style="opacity:.7">
                                            Stempelung&nbsp;{{ $row['log_id'] }}
                                        </div>
                                    @else
                                        <em style="opacity:.7">— keine Stempelung —</em>
                                    @endif
                                </td>

                                {{-- Mitte: was erkannt wurde --}}
                                <td style="padding:.5rem;vertical-align:top;max-width:22rem">
                                    <div style="color:{{ $diffColor }};font-weight:600">
                                        {{ SyncRow::DIFFS[$row['diff']] ?? $row['diff'] }}
                                        @if ($row['start_delta'] || $row['end_delta'])
                                            <span style="font-weight:400">
                                                ({{ $row['start_delta'] ? 'Beginn '.sprintf('%+d', $row['start_delta']).' min' : '' }}{{ ($row['start_delta'] && $row['end_delta']) ? ', ' : '' }}{{ $row['end_delta'] ? 'Ende '.sprintf('%+d', $row['end_delta']).' min' : '' }})
                                            </span>
                                        @endif
                                    </div>
                                    @if ($uncertain)
                                        <div style="color:#d07b1a;font-weight:600">unsicher — Zuordnung geraten</div>
                                    @endif
                                    @if ($row['note'])
                                        <div style="opacity:.8;margin-top:.15rem">{{ $row['note'] }}</div>
                                    @endif
                                    @if ($done)
                                        <div style="margin-top:.15rem;font-weight:600">bereits übernommen</div>
                                    @endif
                                </td>

                                {{-- Richtung: die Entscheidung des Menschen --}}
                                <td style="padding:.5rem;vertical-align:top;white-space:nowrap">
                                    @if ($allowed === [] || $done)
                                        <span style="opacity:.6">—</span>
                                    @else
                                        <label style="display:block">
                                            <input type="radio" value="{{ SyncRow::DIRECTION_NONE }}"
                                                   wire:model="decisions.{{ $row['key'] }}"
                                                   @checked(($this->decisions[$row['key']] ?? SyncRow::DIRECTION_NONE) === SyncRow::DIRECTION_NONE)>
                                            nichts tun
                                        </label>
                                        @if (in_array(SyncRow::DIRECTION_LEFT, $allowed, true))
                                            <label style="display:block">
                                                <input type="radio" value="{{ SyncRow::DIRECTION_LEFT }}"
                                                       wire:model="decisions.{{ $row['key'] }}">
                                                ← nach links
                                            </label>
                                        @endif
                                        @if (in_array(SyncRow::DIRECTION_RIGHT, $allowed, true))
                                            <label style="display:block">
                                                <input type="radio" value="{{ SyncRow::DIRECTION_RIGHT }}"
                                                       wire:model="decisions.{{ $row['key'] }}">
                                                nach rechts →
                                            </label>
                                        @endif
                                    @endif
                                </td>

                                {{-- Rechts: der Stand im Kalender --}}
                                <td style="padding:.5rem;vertical-align:top">
                                    @if ($event)
                                        <div style="font-variant-numeric:tabular-nums">
                                            @if ($event['all_day'])
                                                {{ \Carbon\Carbon::parse($event['start'])->format('d.m.Y') }} <em>(ganztägig)</em>
                                            @else
                                                {{ $fmt($event['start']) }}
                                                @if ($event['end'])
                                                    – {{ $time($event['end']) }}
                                                @endif
                                            @endif
                                        </div>
                                        <div style="opacity:.8">{{ $event['summary'] !== '' ? $event['summary'] : '(ohne Betreff)' }}</div>
                                        <div style="opacity:.6;font-size:.75rem;word-break:break-all">
                                            {{ $event['event_id'] }}
                                        </div>
                                    @else
                                        <em style="opacity:.7">— kein Termin —</em>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
