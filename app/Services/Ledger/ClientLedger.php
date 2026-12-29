<?php

namespace App\Services\Ledger;

use Barryvdh\DomPDF\Facade\Pdf;
use DateTime;
use Illuminate\Support\Facades\Blade;
use App\Models\Client;
use App\Models\Company;
use Filament\Facades\Filament;

/**
 * Partitario clienti [Ticket 302]: calcolo e stampa (PDF, Excel, zip per più clienti) spostati da ListClients
 * per la pagina Partitari. I metodi sono quelli dell'azione 'Partitario' dell'elenco clienti, invariati.
 */
class ClientLedger
{
    /**
     * Stampa del partitario con i dati del modulo: un cliente o tutti (un file), più clienti (zip con un file per cliente)
     */
    public function print(array $data)
    {
        $clientIds = array_values(array_filter((array) ($data['client_id'] ?? [])));                // clienti selezionati

        if (count($clientIds) > 1) {
            return $this->printMultipleLedger($data, $clientIds);                                       // più clienti: zip con un file per cliente
        }

        $data['client_id'] = $clientIds[0] ?? null;                                                     // nessun cliente (tutti) o cliente singolo
        return $this->printLedger($data);
    }

    private function printLedger(array $data)
    {
        // dd($data);
        $input = [];
        $input['client_id'] = $clientId = $data['client_id'] ?? null;
        $input['from_date'] = $fromDate = $data['from_date'] ?? null;
        $input['to_date'] = $toDate = $data['to_date'] ?? null;
        $input['type'] = $type = $data['type'];
        $input['prec_residue'] = $precResidue = $data['prec_residue'];
        $input['docTypes'] = $docTypes = $data['docTypes'];
        $input['output_format'] = $outputFormat = $data['output_format'] ?? 'pdf';

        $residue = $this->getPrecResidue($input);                                                            // residuo precedente
        $saldo = $input['prec_residue'] ? $residue : 0;                                                               // saldo iniziale

        if ($type === 'accrual') {
            $param = $this->createAccrualLedger($input);
        } elseif ($type === 'year') {
            $param = $this->createYearLedger($input);
        } else {
            throw new \InvalidArgumentException("Tipo di partitario non valido: {$type}");
        }

        // $originalParam = $param;                                                                            //
        // $duplicates = 15;                                                                                   //
        // $param = [];                                                                                        //
        // $index = 0;                                                                                         //
        // foreach ($originalParam as $item) {                                                                 //
        //     for ($i = 0; $i < $duplicates; $i++) {                                                          // duplicazione elementi
        //         $param[$index] = $item;                                                                     // usata per test
        //         $param[$index]['order'] = $item['order'] + ($i * 86400000);                                 //
        //         $param[$index]['reg'] = \Carbon\Carbon::parse($item['reg'])->addDays($i)->format('d/m/Y');  //
        //         $index++;                                                                                   //
        //     }                                                                                               //
        // }                                                                                                   //

        usort($param, function ($a, $b) {                                                                   // ordino gli elementi per data di registrazione
            return $a['order'] <=> $b['order'];
        });

        // $saldo = $precResidue ? $residue : 0;
        foreach ($param as &$item) {                                                                        // creo la colonna del saldo
            $saldo += $item['dare'];
            $saldo -= $item['avere'];
            $item['saldo'] = $saldo;
        }

        $temp = $param;
        // $param = $this->closeOpen($data, $temp);                                                            // inserimento 'chiusura/apertura'
        $param = $this->closeOpen($data, $temp, $residue);                                                  // inserimento 'chiusura/apertura'

        // dd($param);

        $tenant = \Filament\Facades\Filament::getTenant();

        if ($outputFormat === 'excel') {
            return $this->generateExcelOutput($data, $residue, $param);
        } else {
            return $this->generatePdfOutput($data, $residue, $param, $tenant);
        }
    }

    private function printMultipleLedger(array $data, array $clientIds)
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'ledger_');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        foreach ($clientIds as $clientId) {
            $response = $this->printLedger(array_merge($data, ['client_id' => $clientId]));                // partitario del singolo cliente

            ob_start();                                                                                     // catturo il contenuto del file generato
            $response->sendContent();
            $content = ob_get_clean();

            preg_match('/filename="([^"]+)"/', $response->headers->get('Content-Disposition') ?? '', $matches); // recupero il nome del file
            $zip->addFromString($matches[1] ?? "Partitario_{$clientId}", $content);
        }

        $zip->close();
        $zipContent = file_get_contents($zipPath);
        unlink($zipPath);

        $from_formatted = $data['from_date'] ? '_' . (new DateTime($data['from_date']))->format('d-m-Y') : '';
        $to_formatted = $data['to_date'] ? '_' . (new DateTime($data['to_date']))->format('d-m-Y') : '';
        $type = $data['type'] === 'accrual' ? '_Competenza' : '_Esercizio';

        return response()->streamDownload(function () use ($zipContent) {
            echo $zipContent;
        }, "Partitari{$from_formatted}{$to_formatted}{$type}.zip", [
            'Content-Type' => 'application/zip',
        ]);
    }

    private function createAccrualLedger(array $input): array
    {
        $param = [];
        $tenant = \Filament\Facades\Filament::getTenant();

        // 1. Recupero fatture filtrate per i tipi di documento selezionati
        $invoices = $tenant
            ->invoices()
            // ->with(['docType', 'client', 'creditNotes', 'activePayments']) // Eager loading per evitare query N+1
            ->with(['docType', 'client', 'creditNotes', 'debitNotes', 'activePayments']) // Eager loading per evitare query N+1
            ->when($input['docTypes'], function($q) use ($input) {
                $q->whereHas('docType', fn($subQ) => $subQ->whereIn('name', $input['docTypes']));
            })
            ->when($input['client_id'], fn($q) => $q->where('client_id', $input['client_id']))
            ->when($input['from_date'], fn($q) => $q->where('invoice_date', '>=', $input['from_date']))
            ->when($input['to_date'], fn($q) => $q->where('invoice_date', '<=', $input['to_date']))
            ->orderBy('invoices.year', 'asc')
            ->orderBy('invoices.sectional_id', 'asc')
            ->orderBy('invoices.number', 'asc')
            ->get();

        foreach ($invoices as $invoice) {
            $amount = $invoice->is_total_with_vat ? $invoice->total : $invoice->no_vat_total;

            // Prepariamo i dati comuni della riga
            $row = [
                'order' => \Carbon\Carbon::parse($invoice->invoice_date)->valueOf(),
                'reg' => \Carbon\Carbon::parse($invoice->invoice_date)->format('d/m/Y'),
                'cliente' => [
                    'nome' => $invoice->client->denomination,
                    'pi' => $invoice->client->vat_code,
                    'cf' => $invoice->client->tax_code,
                ],
                'num_doc' => $invoice->invoiceNumber(),
                'data_doc' => \Carbon\Carbon::parse($invoice->invoice_date)->format('d/m/Y'),
                'desc' => '',
                'dare' => 0,
                'avere' => 0,
            ];

            // Gestione dinamica della descrizione e degli importi in base al tipo di documento
            // (Puoi estendere questo switch con altri codici se necessario)
            switch ($invoice->docType->name) {
                case 'TD01':
                    $row['desc'] = $invoice->is_total_with_vat ? 'FT. VENDITA' : 'FT. VENDITA IVA SOSPESA';
                    $row['dare'] = $amount ?? 0;
                    break;
                case 'TD99':
                    $row['desc'] = 'QUADRATURA';
                    $row['dare'] = $amount ?? 0;
                    break;
                default:
                    // break;
                    // altri tipi selezionati (es: TD24, TD02): come nel partitario per esercizio, invece di una riga vuota a 0
                    $row['desc'] = 'Doc. ' . $invoice->docType->name . '<br>Doc. orig. ' . $invoice->invoiceNumber();
                    $row['dare'] = $amount ?? 0;
                    break;
            }

            $param[] = $row;

            // 2. Note di credito collegate
            if ($invoice->creditNotes) {
                foreach ($invoice->creditNotes as $note) {
                    $noteAmount = $note->is_total_with_vat ? $note->total : $note->no_vat_total;
                    
                    $param[] = [
                        'order' => \Carbon\Carbon::parse($note->invoice_date)->valueOf(),
                        'reg' => \Carbon\Carbon::parse($note->invoice_date)->format('d/m/Y'),
                        'cliente' => [
                            'nome' => $note->client->denomination,
                            'pi' => $note->client->vat_code,
                            'cf' => $note->client->tax_code,
                        ],
                        'num_doc' => $note->invoiceNumber(),
                        'data_doc' => \Carbon\Carbon::parse($note->invoice_date)->format('d/m/Y'),
                        // 'desc' => $invoice->is_total_with_vat ? 'FT. VENDITA N. ACCREDITO' : 'N.C. VENDITA IVA SOSPESA',
                        'desc' => $note->is_total_with_vat ? 'FT. VENDITA N. ACCREDITO' : 'N.C. VENDITA IVA SOSPESA',
                        'dare' => 0,
                        'avere' => $noteAmount ?? 0,
                    ];
                }
            }

            // 3. Note di DEBITO collegate
            if ($invoice->debitNotes) {
                foreach ($invoice->debitNotes as $note) {
                    $noteAmount = $note->is_total_with_vat ? $note->total : $note->no_vat_total;
                    
                    $param[] = [
                        'order' => \Carbon\Carbon::parse($note->invoice_date)->valueOf(),
                        'reg' => \Carbon\Carbon::parse($note->invoice_date)->format('d/m/Y'),
                        'cliente' => [
                            'nome' => $note->client->denomination,
                            'pi' => $note->client->vat_code,
                            'cf' => $note->client->tax_code,
                        ],
                        'num_doc' => $note->invoiceNumber(),
                        'data_doc' => \Carbon\Carbon::parse($note->invoice_date)->format('d/m/Y'),
                        // 'desc' => $invoice->is_total_with_vat ? 'FT. VENDITA N. DEBITO' : 'N.D. VENDITA IVA SOSPESA',
                        'desc' => $note->is_total_with_vat ? 'FT. VENDITA N. DEBITO' : 'N.D. VENDITA IVA SOSPESA',
                        'dare' => $noteAmount ?? 0,
                        'avere' => 0,
                    ];
                }
            }

            // 4. Pagamenti collegati
            if ($invoice->activePayments) {
                foreach ($invoice->activePayments as $payment) {
                    $param[] = [
                        'order' => \Carbon\Carbon::parse($payment->payment_date)->valueOf(),
                        'reg' => \Carbon\Carbon::parse($payment->payment_date)->format('d/m/Y'),
                        'cliente' => [
                            'nome' => $payment->invoice->client->denomination,
                            'pi' => $payment->invoice->client->vat_code,
                            'cf' => $payment->invoice->client->tax_code,
                        ],
                        'num_doc' => $payment->invoice->invoiceNumber(),
                        'data_doc' => $payment->invoice->invoice_date->format('d/m/Y'),
                        'desc' => ($invoice->is_total_with_vat ? 'INCASSO' : 'INCASSO IVA SOSPESA') . 
                                    ' | FAT ' . $payment->invoice->invoiceNumber(). ' ' . \Carbon\Carbon::parse($payment->invoice->invoice_date)->format('d/m/Y'),
                        'dare' => 0,
                        'avere' => $payment->amount ?? 0,
                    ];
                }
            }
        }

        return $param;
    }

    private function createYearLedger(array $input): array
    {
        $param = [];
        $index = 0;
        $tenant = \Filament\Facades\Filament::getTenant();

        // 1. Fatture e note di credito con invoice_date nel periodo
        $invoices = $tenant
            ->invoices()
            ->with(['docType', 'invoice', 'client'])
            ->when($input['docTypes'], function($q) use ($input) {
                $q->whereHas('docType', fn($subQ) => $subQ->whereIn('name', $input['docTypes']));
            })
            ->when($input['client_id'], fn($q) => $q->where('client_id', $input['client_id']))
            ->when($input['from_date'], fn($q) => $q->where('invoice_date', '>=', $input['from_date']))
            ->when($input['to_date'], fn($q) => $q->where('invoice_date', '<=', $input['to_date']))
            ->orderBy('invoices.year', 'asc')
            ->orderBy('invoices.sectional_id', 'asc')
            ->orderBy('invoices.number', 'asc')
            ->get();

        foreach ($invoices as $invoice) {
            $amount = $invoice->is_total_with_vat ? $invoice->total : $invoice->no_vat_total;

            $row = [
                'order' => \Carbon\Carbon::parse($invoice->invoice_date)->valueOf(),
                'reg' => \Carbon\Carbon::parse($invoice->invoice_date)->format('d/m/Y'),
                'cliente' => [
                    'nome' => $invoice->client->denomination,
                    'pi' => $invoice->client->vat_code,
                    'cf' => $invoice->client->tax_code,
                ],
                'num_doc' => $invoice->invoiceNumber(),
                'data_doc' => \Carbon\Carbon::parse($invoice->invoice_date)->format('d/m/Y'),
                'desc' => '',
                'dare' => 0,
                'avere' => 0,
            ];

            switch ($invoice->docType->name) {
                case 'TD01':
                    $row['desc'] = $invoice->is_total_with_vat ? 'FT. VENDITA' : 'FT. VENDITA IVA SOSPESA';
                    $row['dare'] = $amount ?? 0;
                    break;
                case 'TD04':
                    $row['desc'] = $invoice->is_total_with_vat ? 'FT. VENDITA N. ACCREDITO' : 'N.C. VENDITA IVA SOSPESA';
                    $row['avere'] = $amount ?? 0;
                    break;
                case 'TD05':
                    $row['desc'] = $invoice->is_total_with_vat ? 'FT. VENDITA N. DEBITO' : 'N.D. VENDITA IVA SOSPESA';
                    $row['dare'] = $amount ?? 0;
                    break;
                case 'TD99': 
                    $row['desc'] = 'QUADRATURA';
                    $row['dare'] = $amount ?? 0;
                    break;
                default:
                    // Gestione dinamica nel caso in cui arrivino codici documento extra (es: TD24, TD02)
                    $row['desc'] = 'Doc. ' . $invoice->docType->name . '<br>Doc. orig. ' . $invoice->invoiceNumber();
                    $row['dare'] = $amount ?? 0;
                    break;
            }

            $param[] = $row;
        }

        // 2. Pagamenti con payment_date nel periodo, INDIPENDENTEMENTE dalla data della fattura collegata
        $payments = \App\Models\ActivePayments::query()
            ->where('company_id', $tenant->id)
            ->with('invoice.client')
            ->whereHas('invoice', function ($q) use ($input) {
                $q->when($input['client_id'], fn($qq) => $qq->where('client_id', $input['client_id']));
            })
            ->when($input['from_date'], fn($q) => $q->where('payment_date', '>=', $input['from_date']))
            ->when($input['to_date'], fn($q) => $q->where('payment_date', '<=', $input['to_date']))
            ->get();

        foreach ($payments as $payment) {
            $param[] = [
                'order' => \Carbon\Carbon::parse($payment->payment_date)->valueOf(),
                // 'reg' => \Carbon\Carbon::parse($payment->created_at)->format('d/m/Y'),
                'reg' => \Carbon\Carbon::parse($payment->payment_date)->format('d/m/Y'),
                'cliente' => [
                    'nome' => $payment->invoice->client->denomination,
                    'pi' => $payment->invoice->client->vat_code,
                    'cf' => $payment->invoice->client->tax_code,
                ],
                'num_doc' => $payment->invoice->invoiceNumber(),
                'data_doc' => $payment->invoice->invoice_date->format('d/m/Y'),
                'desc' => ($payment->invoice->is_total_with_vat ? 'INCASSO' : 'INCASSO IVA SOSPESA') .
                                    ' | FAT ' . $payment->invoice->invoiceNumber(). ' ' . \Carbon\Carbon::parse($payment->invoice->invoice_date)->format('d/m/Y'),
                'dare' => 0,
                'avere' => $payment->amount ?? 0,
            ];
        }

        return $param;
    }

    private function getPrecResidue(array $data)
    {
        $type = $data['type'] ?? 'accrual';
        $historicResidue = 0;

        if ($data['client_id']) {
            $client = Client::find($data['client_id']);
            $historicResidue = $client ? (float) $client->residue : 0;
        } else {
            $historicResidue = (float) Client::sum('residue');
        }

        if (!$data['from_date']) {
            return $historicResidue;
        }

        $tenant = \Filament\Facades\Filament::getTenant();

        // 1. Fatture/quadrature (TD01, TD99) con invoice_date < from_date: dare pregresso
        //    tipi documento allineati alla selezione "Documenti da inserire" (le note sono gestite al punto 2)
        $selectedTypes = array_values(array_diff((array) ($data['docTypes'] ?? []), ['TD04', 'TD05']));
        $invoiceTypes = $selectedTypes ?: ['TD01', 'TD99'];
        $invoicesQuery = $tenant
            ->invoices()
            // ->whereHas('docType', fn($q) => $q->whereIn('name', ['TD01', 'TD99']))
            ->whereHas('docType', fn($q) => $q->whereIn('name', $invoiceTypes))
            ->where('invoices.invoice_date', '<', $data['from_date'])
            ->when($data['client_id'], fn($q) => $q->where('invoices.client_id', $data['client_id']));

        $totalDare = 0;
        foreach ((clone $invoicesQuery)->get() as $invoice) {
            $totalDare += $invoice->is_total_with_vat ? $invoice->total : $invoice->no_vat_total;
        }

        // 2. Note di credito (TD04): avere pregresso, note di debito (TD05): dare pregresso
        //    la logica CAMBIA in base al tipo di partitario
        $notesQuery = $tenant
            ->invoices()
            ->with('docType')
            ->whereHas('docType', fn($q) => $q->whereIn('name', ['TD04', 'TD05']))
            ->when($data['client_id'], fn($q) => $q->where('invoices.client_id', $data['client_id']));

        if ($type === 'accrual') {
            // Competenza: contano le note collegate alle fatture pregresse, indipendentemente dalla loro data,
            // perché nel partitario compaiono solo insieme alla fattura a cui sono collegate
            $notesQuery->whereIn('invoices.parent_id', (clone $invoicesQuery)->select('invoices.id'));
        } else {
            // Esercizio: contano le note con invoice_date < from_date,
            // perché le note dopo from_date compariranno come righe indipendenti
            $notesQuery->where('invoices.invoice_date', '<', $data['from_date']);
            // solo i tipi di nota selezionati, come per le righe del partitario
            if (!empty($data['docTypes'])) {
                $notesQuery->whereHas('docType', fn($q) => $q->whereIn('name', array_intersect(['TD04', 'TD05'], (array) $data['docTypes'])));
            }
        }

        $totalAvereNote = 0;
        $totalDareNote = 0;
        foreach ($notesQuery->get() as $note) {
            $noteAmount = $note->is_total_with_vat ? $note->total : $note->no_vat_total;
            if ($note->docType->name === 'TD04') {
                $totalAvereNote += $noteAmount;
            } else {
                $totalDareNote += $noteAmount;
            }
        }

        // 3. Pagamenti: la logica CAMBIA in base al tipo di partitario
        if ($type === 'accrual') {
            // Competenza: contano TUTTI i pagamenti collegati alle fatture pregresse,
            // indipendentemente da payment_date (non compariranno mai come riga separata)
            // $totalPayment = (float) (clone $invoicesQuery)->sum('total_payment');
            // somma dei pagamenti registrati (stessa fonte delle righe del partitario) e non della colonna total_payment
            $totalPayment = (float) \App\Models\ActivePayments::query()
                ->where('company_id', $tenant->id)
                ->whereIn('invoice_id', (clone $invoicesQuery)->select('invoices.id'))
                ->sum('amount');
        } else {
            // Esercizio: contano solo i pagamenti con payment_date < from_date, su QUALSIASI fattura,
            // perché i pagamenti dopo from_date compariranno come righe indipendenti
            $totalPayment = (float) \App\Models\ActivePayments::query()
                ->where('company_id', $tenant->id)
                ->whereHas('invoice', fn($q) => $q->when($data['client_id'], fn($qq) => $qq->where('client_id', $data['client_id'])))
                ->where('payment_date', '<', $data['from_date'])
                ->sum('amount');
        }

        $residue = $historicResidue + $totalDare + $totalDareNote - $totalAvereNote - $totalPayment;

        return (float) $residue;
    }

    // private function closeOpen($data, $temp)
    private function closeOpen($data, $temp, ?float $residue = null)                                    // $residue: già calcolato da printLedger
    {
        $param = [];
        $index = 0;
        // $residue = $this->getPrecResidue($data);
        $residue = $residue ?? $this->getPrecResidue($data);

        for ($i = 0; $i < count($temp); $i++) {
            $param[$index] = $temp[$i];
            $currentSaldo = $temp[$i]['saldo'];

            $currentYear = \Carbon\Carbon::createFromTimestampMs($temp[$i]['order'])->year;

            if ($i < count($temp) - 1) {
                $nextYear = \Carbon\Carbon::createFromTimestampMs($temp[$i + 1]['order'])->year;

                if ($currentYear !== $nextYear) {
                    $amountToClose = $currentSaldo;                                            // saldo reale accumulato fino a qui

                    $dareChiusura = $amountToClose < 0 ? abs($amountToClose) : 0;
                    $avereChiusura = $amountToClose > 0 ? $amountToClose : 0;

                    $param[++$index] = [
                        'auto' => true,
                        'order' => \Carbon\Carbon::create($currentYear, 12, 31, 23, 59, 59)->valueOf(),
                        'reg' => \Carbon\Carbon::create($currentYear, 12, 31)->format('d/m/Y'),
                        'cliente' => ['nome' => '', 'pi' => '', 'cf' => ''],
                        'num_doc' => '',
                        'data_doc' => '',
                        'desc' => 'SALDO CHIUSURA AL 31/12/' . $currentYear,
                        'dare' => $dareChiusura,
                        'avere' => $avereChiusura,
                        'saldo' => 0,
                    ];

                    $dareApertura = $amountToClose > 0 ? $amountToClose : 0;
                    $avereApertura = $amountToClose < 0 ? abs($amountToClose) : 0;

                    $param[++$index] = [
                        'auto' => true,
                        'order' => \Carbon\Carbon::create($nextYear, 1, 1)->startOfDay()->valueOf(),
                        'reg' => \Carbon\Carbon::create($nextYear, 1, 1)->format('d/m/Y'),
                        'cliente' => ['nome' => '', 'pi' => '', 'cf' => ''],
                        'num_doc' => '',
                        'data_doc' => '',
                        'desc' => 'SALDO APERTURA AL 01/01/' . $nextYear,
                        'dare' => $dareApertura,
                        'avere' => $avereApertura,
                        'saldo' => 0,
                    ];
                }
            }

            $index++;
        }

        usort($param, fn($a, $b) => $a['order'] <=> $b['order']);

        $currentSaldo = $data['prec_residue'] ? $residue : 0;
        foreach ($param as &$entry) {
            $currentSaldo += $entry['dare'] - $entry['avere'];
            $entry['saldo'] = $currentSaldo;
        }

        return $param;
    }

    private function generatePdfOutput(array $data, float $residue, array $param, Company $tenant)
    {
        $clientName = $data['client_id'] ? '_' . Client::find($data['client_id'])->denomination : '';
        $type = $data['type'] === 'accrual' ? '_Competenza' : '_Esercizio';
        $span = '';
        $from_formatted = $data['from_date'] ? (new DateTime($data['from_date']))->format('d-m-Y') : null;
        $to_formatted = $data['to_date'] ? (new DateTime($data['to_date']))->format('d-m-Y') : null;
        if ($data['from_date'] && $data['to_date']) $span .= "_Dal {$from_formatted} al {$to_formatted}";
        else if ($data['from_date']) $span .= "_Dal {$from_formatted}";
        else if ($data['to_date']) $span .= "_Fino al {$to_formatted}";
        return response()->streamDownload(function () use ($data, $residue, $param, $tenant) {
            echo Pdf::loadHTML(
                Blade::render('pdf.ledger', [
                    'company' => $tenant,
                    'filters' => $data,
                    'residue' => $residue,
                    'data' => $param,
                ])
            )
                ->setPaper('A4', 'portrait')
                // ->stream();
                ->output();     // output(): solo il PDF; stream() dentro streamDownload metteva le intestazioni HTTP nel file prima di %PDF
        }, "Partitario{$clientName}{$type}{$span}.pdf");
    }

    // Metodo per generare output Excel
    protected function generateExcelOutput(array $data, float $residue, array $param)
    {
        // Prepara i dati per Excel
        $excelData = [];

        // Header
        $excelData[] = [
            'Data Reg.',
            'Cliente',
            'P.IVA',
            'Cod.Fiscale',
            'Num. Doc.',
            'Data Doc.',
            'Descrizione',
            'Dare',
            'Avere',
            'Saldo'
        ];

        // Se c'è un residuo precedente, aggiungilo come prima riga
        if ($data['prec_residue']) {
            $excelData[] = [
                '',
                '',
                '',
                '',
                '',
                '',
                'Residuo precedente',
                '',
                '',
                $residue
            ];
        }

        // Dati del partitario
        foreach ($param as $row) {
            $excelData[] = [
                $row['reg'],
                $row['cliente']['nome'] ?? '',
                $row['cliente']['pi'] ?? '',
                $row['cliente']['cf'] ?? '',
                $row['num_doc'] ?? '',
                $row['data_doc'] ?? '',
                strip_tags(str_replace('<br>', ' - ', $row['desc'] ?? '')), // Rimuove HTML e sostituisce <br>
                $row['dare'] ?? 0,
                $row['avere'] ?? 0,
                $row['saldo'] ?? 0
            ];
        }

        $clientName = $data['client_id'] ? '_' . Client::find($data['client_id'])->denomination : '';
        $type = $data['type'] === 'accrual' ? '_Competenza' : '_Esercizio';
        $span = '';
        $from_formatted = $data['from_date'] ? (new DateTime($data['from_date']))->format('d-m-Y') : null;
        $to_formatted = $data['to_date'] ? (new DateTime($data['to_date']))->format('d-m-Y') : null;
        if ($data['from_date'] && $data['to_date']) $span .= "_Dal {$from_formatted} al {$to_formatted}";
        else if ($data['from_date']) $span .= "_Dal {$from_formatted}";
        else if ($data['to_date']) $span .= "_Fino al {$to_formatted}";

        return response()->streamDownload(function () use ($excelData) {
            // Crea un nuovo spreadsheet
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();

            // Imposta il titolo del foglio
            $sheet->setTitle('Partitario');

            // Scrive i dati
            $sheet->fromArray($excelData, null, 'A1');

            // Formattazione header
            $headerStyle = [
                'font' => ['bold' => true],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'E0E0E0']
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN
                    ]
                ]
            ];
            $sheet->getStyle('A1:J1')->applyFromArray($headerStyle);

            // Formattazione colonne numeriche (Dare, Avere, Saldo)
            $numberStyle = [
                'numberFormat' => ['formatCode' => '#,##0.00']
            ];
            $sheet->getStyle('H:J')->applyFromArray($numberStyle);

            // Auto-dimensiona le colonne
            foreach (range('A', 'J') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            // Crea il writer e salva
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save('php://output');
        }, "Partitario{$clientName}{$type}{$span}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="Partitario_{$clientName}_{$type}{$span}.xlsx"'
        ]);
    }
}
