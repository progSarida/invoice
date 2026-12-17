{{--
    Elenco dei pagamenti anticipati del fornitore, nella modale "Collega pagamento anticipato" della fattura passiva.
    Colori rispetto al residuo della fattura (con la tolleranza sui pagamenti passivi dell'azienda):
    verde = importo uguale, giallo = inferiore, rosso = superiore.
    Cliccando un pagamento si apre l'azione linkAdvancePayment della pagina (con conferma se l'importo è diverso dal residuo).
--}}
@php
    $styles = [
        'equal' => ['color' => 'success', 'label' => 'uguale al residuo'],
        'lower' => ['color' => 'warning', 'label' => 'inferiore al residuo'],
        'higher' => ['color' => 'danger', 'label' => 'superiore al residuo'],
    ];
@endphp

<div style="display: flex; flex-direction: column; gap: 0.5rem;">
    <div style="font-size: 0.875rem;">
        Residuo della fattura: <strong>€ {{ number_format($residual, 2, ',', '.') }}</strong>
    </div>

    @if ($blockedReason)
        {{-- fattura con una validazione che non consente il collegamento: elenco solo consultabile --}}
        <div style="padding: 0.5rem 0.75rem; border-radius: 0.5rem; background: rgba(var(--danger-500), 0.1); color: rgb(var(--danger-600)); font-size: 0.875rem;">
            {{ $blockedReason }}
        </div>
    @endif

    @foreach ($payments as $payment)
        @php
            $color = $styles[$payment['comparison']]['color'];
            $tag = $blockedReason ? 'div' : 'button';
        @endphp
        <{{ $tag }}
            @unless ($blockedReason)
                type="button"
                wire:click="mountAction('linkAdvancePayment', { payment: {{ $payment['id'] }} })"
                title="Collega il pagamento alla fattura"
            @endunless
            style="display: flex; justify-content: space-between; align-items: center; gap: 1rem; width: 100%; text-align: left;
                   padding: 0.5rem 0.75rem; border-radius: 0.5rem; border: 1px solid rgb(var(--{{ $color }}-500));
                   background: rgba(var(--{{ $color }}-500), 0.1); {{ $blockedReason ? 'opacity: 0.6;' : 'cursor: pointer;' }}"
        >
            <span style="display: flex; flex-direction: column;">
                <span>
                    Pagamento del {{ $payment['date'] }}
                    @if ($payment['type']) · {{ $payment['type'] }} @endif
                </span>
                @if ($payment['note'])
                    <span style="font-size: 0.75rem; opacity: 0.75;">{{ $payment['note'] }}</span>
                @endif
            </span>
            <span style="display: flex; flex-direction: column; align-items: flex-end; white-space: nowrap;">
                <strong style="color: rgb(var(--{{ $color }}-600));">€ {{ number_format($payment['amount'], 2, ',', '.') }}</strong>
                <span style="font-size: 0.75rem; color: rgb(var(--{{ $color }}-600));">{{ $styles[$payment['comparison']]['label'] }}</span>
            </span>
        </{{ $tag }}>
    @endforeach
</div>
