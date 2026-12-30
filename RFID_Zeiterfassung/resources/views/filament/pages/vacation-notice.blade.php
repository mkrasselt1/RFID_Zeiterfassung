@php use App\Models\Absence; @endphp
<x-filament-panels::page>
    @php
        $notice = $this->getNotice();
        $b = $this->getBreakdown();
        $year = $this->getYear();
    @endphp

    @if(empty($b))
        <x-filament::section>
            <x-slot name="heading">Kein Urlaubsanspruch hinterlegt</x-slot>
            <p class="text-sm text-gray-500">
                In Ihrem Vertrag ist kein Urlaubsanspruch eingetragen. Bitte wenden Sie sich
                an die Personalabteilung — ohne diese Angabe lässt sich Ihr Resturlaub nicht
                berechnen.
            </p>
        </x-filament::section>
    @else
        {{-- Die Zahlen zuerst, und zwar vollständig: Anspruch, Übertrag,
             Genommenes und was bleibt. Eine Belehrung, die nur eine Restzahl
             nennt, kann niemand nachvollziehen. --}}
        <x-filament::section>
            <x-slot name="heading">Ihr Urlaub {{ $year }}</x-slot>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;">
                @php
                    $tiles = [
                        ['Anspruch ' . $year, $this->formatDays($b['entitlement']) . ' T', ''],
                        ['Aus Vorjahren', $this->formatDays($b['carry_total']) . ' T',
                            $b['carry_total'] < 0 ? '#d03b3b' : ''],
                        ['Bereits genommen', $this->formatDays($b['taken']) . ' T', ''],
                        ['Noch offen', $this->formatDays($b['available']) . ' T',
                            $b['available'] > 0 ? '#0ca30c' : ''],
                    ];
                @endphp
                @foreach($tiles as [$label, $value, $color])
                    <div style="border:1px solid rgba(127,127,127,.28);border-radius:8px;
                                padding:10px 12px;background:rgba(127,127,127,.06);">
                        <div style="font-size:11px;opacity:.65;line-height:1.3;">{{ $label }}</div>
                        <div style="font-weight:600;margin-top:3px;font-size:20px;{{ $color ? 'color:'.$color.';' : '' }}">
                            {{ $value }}
                        </div>
                    </div>
                @endforeach
            </div>

            @if($b['carry_total'] > 0)
                <p class="text-sm text-gray-500" style="margin-top:12px;">
                    Von den {{ $this->formatDays($b['carry_total']) }} Tagen aus Vorjahren sind
                    <strong>{{ $this->formatDays($b['carry_statutory']) }}</strong> gesetzlicher
                    Mindesturlaub@if($b['carry_extra'] > 0) und
                    <strong>{{ $this->formatDays($b['carry_extra']) }}</strong> Mehrurlaub@endif.
                </p>
            @endif
        </x-filament::section>

        @if($notice)
            {{-- Die eigentliche Aufforderung. Sie muss konkret sein und den
                 drohenden Verfall benennen — ein allgemeiner Hinweis genügt
                 nach der Rechtsprechung nicht. --}}
            <x-filament::section>
                <x-slot name="heading">Bitte nehmen Sie Ihren Urlaub</x-slot>

                <div class="text-sm" style="line-height:1.6;">
                    <p>
                        Sie haben für {{ $year }} noch
                        <strong>{{ $this->formatDays($notice->remaining_days) }} Urlaubstage</strong>
                        offen. Wir fordern Sie hiermit auf, diesen Urlaub zu beantragen und zu
                        nehmen.
                    </p>

                    @if($notice->deadline)
                        <p style="margin-top:10px;">
                            Für den Mehrurlaub — die Tage über dem gesetzlichen Mindesturlaub
                            hinaus, bei Ihnen derzeit
                            {{ $this->formatDays($notice->extra_days) }} Tage — ist vertraglich
                            vereinbart, dass er zum
                            <strong>{{ $notice->deadline->format('d.m.Y') }}</strong> verfällt.
                            Was Sie bis dahin nicht genommen haben, geht verloren.
                        </p>
                        @if($notice->statutory_days > 0)
                            <p style="margin-top:10px;">
                                Ihr gesetzlicher Mindesturlaub von derzeit
                                {{ $this->formatDays($notice->statutory_days) }} Tagen verfällt
                                nicht allein durch Zeitablauf.
                            </p>
                        @endif
                    @else
                        <p style="margin-top:10px;">
                            Für Ihren Urlaub ist keine Verfallsfrist vereinbart. Er verfällt daher
                            nicht allein dadurch, dass das Jahr endet.
                        </p>
                    @endif

                    <p style="margin-top:10px;" class="text-gray-500">
                        Urlaub beantragen Sie unter <em>Abwesenheiten</em>. Wenn sich nicht
                        einrichten lässt, dass Sie Ihren Urlaub nehmen können, melden Sie sich
                        bitte bei Ihrer Führungskraft oder der Personalabteilung.
                    </p>
                </div>

                <div style="margin-top:16px;padding-top:14px;border-top:1px solid rgba(127,127,127,.2);">
                    @if($notice->acknowledged())
                        <p class="text-sm" style="color:#0ca30c;font-weight:600;">
                            Sie haben diesen Hinweis am
                            {{ $notice->acknowledged_at->format('d.m.Y') }} um
                            {{ $notice->acknowledged_at->format('H:i') }} Uhr zur Kenntnis genommen.
                        </p>
                        <p class="text-sm text-gray-500" style="margin-top:4px;">
                            Ihr Urlaubsanspruch ändert sich dadurch nicht. Die Bestätigung hält nur
                            fest, dass Sie informiert wurden.
                        </p>
                    @else
                        <p class="text-sm text-gray-500" style="margin-bottom:10px;">
                            Mit der Bestätigung halten wir fest, dass Sie diesen Hinweis gelesen
                            haben. Ihr Urlaubsanspruch ändert sich dadurch nicht, und Sie
                            verzichten auf nichts.
                        </p>
                        <x-filament::button wire:click="acknowledge" icon="heroicon-o-check">
                            Zur Kenntnis genommen
                        </x-filament::button>
                    @endif
                </div>
            </x-filament::section>
        @else
            <x-filament::section>
                <x-slot name="heading">Nichts offen</x-slot>
                <p class="text-sm text-gray-500">
                    Für {{ $year }} ist derzeit kein Resturlaub offen. Sobald wieder Tage zur
                    Verfügung stehen, finden Sie hier den Hinweis dazu.
                </p>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
