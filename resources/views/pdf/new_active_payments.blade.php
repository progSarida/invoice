<!DOCTYPE html>
<html>
<head>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 12px;
        }
        table {
            border-collapse: collapse;
            width: 100%;
            border: 2px solid black;
        }
        th, td {
            border: none;
            padding: 4px;
            text-align: left;
        }
        thead th {
            border-top: 2px solid black;
            border-bottom: 2px solid black;
        }
        /* Il tratteggio separa i blocchi di record, non le righe dello stesso record */
        tbody tr.record-start td {
            border-top: 1px dashed black;
        }
        tbody tr.record-detail td {
            padding-top: 0;
        }
        tbody tr:last-child td {
            border-bottom: 2px solid black;
        }
        tr td:first-child,
        tr th:first-child {
            border-left: 2px solid black;
        }
        tr td:last-child,
        tr th:last-child {
            border-right: 2px solid black;
        }
    </style>
</head>
<body>
    @php
        $client = '';
        $clientId = $filters['invoice_client_id']['value'] ?? null;
        if ($clientId) {
            $client = \App\Models\Client::find($clientId)?->denomination;
        }
    @endphp
    <h2 style="text-align: center"><u>Elenco Riscossioni {{ $client }}</u></h2>
    @php
        function euroFormat($value) {
            return number_format($value, 2, ',', '.') . ' €';
        }
    @endphp
    @if(!empty($filters))
        <p><strong>Filtri applicati:</strong></p>
        <ul>
            @if($search)
                <li>Ricerca: {{ $search }}</li>
            @endif
            @php
                $fieldTranslations = [
                    'invoice_number' => 'Numero fattura',
                    'invoice_tax_type' => 'Entrata',
                    'validated' => 'Riscossioni validate',
                    'contract_accrual_types' => 'Gestioni', // MODIFICA: Cambiato da 'contract_accrual_type_id' a 'contract_accrual_types'
                    'invoice_year' => 'Anno fattura',
                    'invoice_budget_year' => 'Anno bilancio',
                    'invoice_accrual_year' => 'Anno competenza',
                    'invoice_client_type' => 'Tipo cliente',
                    'payment_date_range' => 'Data riscossione',                  // [Ticket 292]
                    'invoice_date_range' => 'Data fattura',                 // [Ticket 292]
                ];
                $fieldValues = [
                    'invoice_client_type' => [
                        'private' => 'Privato',
                        'public' => 'Pubblica Amministrazione',
                    ],
                    'validated' => [
                        'si' => 'Sì',
                        'no' => 'No'
                    ],
                    'invoice_tax_type' => [
                        'cds' => 'Codice della Strada',
                        'ici' => 'Imposta Comunale sugli Immobili',
                        'imu' => 'Imposta Municipale Unica',
                        'libero' => 'Libera',
                        'parcheggio' => 'Parcheggio',
                        'pubblicita' => 'Imposta sulla Pubblicità',
                        'tari' => 'Tassa sui Rifiuti',
                        'tep' => 'TEP',
                        'tosap' => 'Tassa per l\'Occupazione del Suolo Pubblico',
                    ],
                    'contract_accrual_types' => \App\Models\AccrualType::pluck('name', 'id')->toArray(), // MODIFICA: Cambiato da 'contract_accrual_type_id' a 'contract_accrual_types'
                ];
            @endphp
            @foreach($filters as $field => $data)
                @continue($field === 'invoice_client_id')
                @php
                    $label = $fieldTranslations[$field] ?? ucfirst($field);
                    $displayValues = [];
                    // intervalli di date (riscossione e data fattura) [Ticket 292]
                    if (in_array($field, ['payment_date_range', 'invoice_date_range'])) {
                        $prefix = str_replace('_date_range', '', $field);  // payment o invoice
                        $from = $data[$prefix . '_from_date'] ?? null;
                        $to = $data[$prefix . '_to_date'] ?? null;

                        if ($from && $to) {
                            $displayValues[] = 'dal ' . \Carbon\Carbon::parse($from)->format('d/m/Y')
                                . ' al ' . \Carbon\Carbon::parse($to)->format('d/m/Y');
                        } elseif ($from) {
                            $displayValues[] = 'dal ' . \Carbon\Carbon::parse($from)->format('d/m/Y');
                        } elseif ($to) {
                            $displayValues[] = 'al ' . \Carbon\Carbon::parse($to)->format('d/m/Y');
                        }
                    } elseif (isset($data['number'])) {
                        $displayValues[] = sprintf('%03d', $data['number']);
                    } elseif ($field === 'contract_accrual_types') { // MODIFICA: Gestione specifica per contract_accrual_types
                        if (isset($data['values'])) {
                            foreach ($data['values'] as $val) {
                                $displayValues[] = $fieldValues['contract_accrual_types'][$val] ?? \App\Models\AccrualType::find($val)?->name ?? $val;
                            }
                        } elseif (isset($data['value'])) {
                            $displayValues[] = $fieldValues['contract_accrual_types'][$data['value']] ?? \App\Models\AccrualType::find($data['value'])?->name ?? $data['value'];
                        }
                    } elseif (isset($data['value'])) {
                        $value = $data['value'];
                        if ($value === '') {
                            $displayValues[] = 'Tutti';
                        } elseif (isset($fieldValues[$field][$value])) {
                            $displayValues[] = $fieldValues[$field][$value];
                        } elseif (\App\Enums\ClientType::tryFrom($value)?->getLabel()) {
                            $displayValues[] = \App\Enums\ClientType::tryFrom($value)?->getLabel();
                        } else {
                            $displayValues[] = $value;
                        }
                    } elseif (isset($data['values'])) {
                        foreach ($data['values'] as $val) {
                            if (isset($fieldValues[$field][$val])) {
                                $displayValues[] = $fieldValues[$field][$val];
                            } else {
                                $displayValues[] = $val;
                            }
                        }
                    }
                @endphp
                @if (!empty($displayValues))
                    <li>{{ $label }}: {{ implode(', ', $displayValues) }}</li>
                @endif
            @endforeach
        </ul>
    @endif
    <table>
        <thead>
            <tr>
                <th>Fattura (Tipo)</th>
                <th>CC</th>
                <th>Cliente</th>
                <th>Data fattura</th>
                <th>Fattura</th>
                <th>Nota credito</th>
                <th>Importo</th>
                <th>Data</th>
                <th>Residuo</th>
            </tr>
        </thead>
        <tbody>
            @foreach($payments as $payment)
                @php
                    $notes = $payment->invoice->creditNotes?->sum('total') ?? 0;
                    $payments = $payment->invoice->activePayments?->sum('amount') ?? 0;
                    $residue = $payment->invoice->total - ($notes + $payments);
                @endphp
                <tr class="record-start">
                    <td>{{ $payment->invoice->getNewInvoiceNumber() }} ({{$payment->invoice->docType->name}})</td>
                    <td>{{ $payment->invoice->client->city->code }}</td>
                    <td>{{ $payment->invoice->client->denomination }}</td>
                    <td>{{ \Carbon\Carbon::parse($payment->invoice->invoice_date)->format('d/m/Y') }}</td>
                    <td>{{ euroFormat($payment->invoice->total) }}</td>
                    <td>{{ euroFormat($notes) }}</td>
                    <td>{{ euroFormat($payment->amount) }}</td>
                    <td>{{ \Carbon\Carbon::parse($payment->payment_date)->format('d/m/Y') }}</td>
                    <td>{{ euroFormat($residue) }}</td>
                </tr>
                <tr class="record-detail">
                    <td colspan="9"><strong>Descrizione:</strong> {{ $payment->description }}</td>
                </tr>
                <tr class="record-detail">
                    <td colspan="9"><strong>Note:</strong> {{ $payment->note }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
