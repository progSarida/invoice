<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\Pages;

use App\Filament\Support\ScrollsFilteredNavigation;
use App\Enums\PaymentType;
use App\Enums\PiValidationStatus;
use App\Filament\Company\Resources\PassiveInvoiceResource;
use App\Models\DocType;
use App\Models\PassiveInvoice;
use App\Models\PassivePayment;
use App\Models\PiValidation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Colors\Color;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

class EditPassiveInvoice extends EditRecord
{
    // scorrimento prec./succ. limitato all'elenco filtrato [Ticket 182, 184]
    use ScrollsFilteredNavigation;
    use \App\Filament\Support\LocksRecordWhileEditing;          // un solo utente in modifica: copre operazioni, voci e pagamenti della fattura [Ticket 333]

    protected static string $resource = PassiveInvoiceResource::class;

    #[On('refreshEditPage')]
    public function refreshRecord(): void
    {
        $this->record->refresh();
        $this->fillForm();
    }

    public function getTitle(): string | Htmlable
    {
        $number = $this->record->number;
        $doc = DocType::where('name', $this->record->doc_type)->select('description')->first()->description;
        $date = Carbon::parse($this->record->invoice_date)->format('d/m/Y');

        // return $doc . " n. " . $number . " del " . $date;
        return "n.ro " . $number . " del " . $date;
    }

    protected function getHeaderActions(): array
    {
         $currentDoc = $this->record;
        // Precedente per ID: semplicemente ID minore
        $previousIDoc = $this->filteredNavigationQuery()->where('id', '<', $currentDoc->id)->orderBy('id', 'desc')->first();
        // Successivo per ID: semplicemente ID maggiore
        $nextIDoc = $this->filteredNavigationQuery()->where('id', '>', $currentDoc->id)->orderBy('id', 'asc')->first();
        // Precedente per invoice_date: data precedente O stessa data con ID minore
        $previousDDoc = $this->filteredNavigationQuery()->where(function ($query) use ($currentDoc) {
                $query->where('invoice_date', '<', $currentDoc->invoice_date)
                    ->orWhere(function ($q) use ($currentDoc) {
                        $q->where('invoice_date', '=', $currentDoc->invoice_date)
                        ->where('id', '<', $currentDoc->id);
                    });
            })
            ->orderBy('invoice_date', 'desc')->orderBy('id', 'desc')->first();
        // Successivo per invoice_date: data successiva O stessa data con ID maggiore
        $nextDDoc = $this->filteredNavigationQuery()->where(function ($query) use ($currentDoc) {
                $query->where('invoice_date', '>', $currentDoc->invoice_date)
                    ->orWhere(function ($q) use ($currentDoc) {
                        $q->where('invoice_date', '=', $currentDoc->invoice_date)
                        ->where('id', '>', $currentDoc->id);
                    });
            })
            ->orderBy('invoice_date', 'asc')->orderBy('id', 'asc')->first();

        return [
            // Scorrimento fatture
            Actions\Action::make('previous_d_doc')
                ->label('Data prec.')
                ->color('info')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousDDoc) { return $previousDDoc;})
                ->action(function () use ($previousDDoc) {
                    // $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $previousDDoc->id]));
                    $this->redirect(static::editOrViewUrl($previousDDoc));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('next_d_doc')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDDoc) { return $nextDDoc;})
                ->action(function () use ($nextDDoc) {
                    // $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $nextDDoc->id]));
                    $this->redirect(static::editOrViewUrl($nextDDoc));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('previous_i_doc')
                ->label('Id prec.')
                ->color('gray')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousIDoc) { return $previousIDoc;})
                ->action(function () use ($previousIDoc) {
                    // $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $previousIDoc->id]));
                    $this->redirect(static::editOrViewUrl($previousIDoc));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('next_i_doc')
                ->label('Id succ.')
                ->color('gray')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextIDoc) { return $nextIDoc;})
                ->action(function () use ($nextIDoc) {
                    // $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $nextIDoc->id]));
                    $this->redirect(static::editOrViewUrl($nextIDoc));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            // Pagamenti registrati prima dell'arrivo della fattura (anticipati): elenco cliccabile per collegarli alla fattura.
            // Visibile solo a chi può creare o modificare i pagamenti e solo se il fornitore ha pagamenti anticipati.
            Actions\Action::make('advance_payments')
                ->label('Collega pagamento anticipato')
                ->icon('heroicon-o-link')
                ->color('warning')
                ->visible(fn (PassiveInvoice $record) => $this->canLinkAdvancePayments() && $this->getAdvancePayments($record)->isNotEmpty())
                ->modalHeading(fn (PassiveInvoice $record) => 'Pagamenti anticipati di ' . $record->supplier?->denomination)
                ->modalDescription('Clicca il pagamento da collegare alla fattura. Verde: importo uguale al residuo; giallo: inferiore; rosso: superiore.')
                ->modalContent(fn (PassiveInvoice $record) => view('filament.passive-invoices.advance-payments', [
                    'residual' => $record->residual,
                    'blockedReason' => $this->getAdvanceLinkBlockReason($record),
                    'payments' => $this->getAdvancePayments($record)->map(fn (PassivePayment $payment) => [
                        'id' => $payment->id,
                        'date' => $payment->payment_date?->format('d/m/Y') ?? 'data N.D.',
                        'amount' => (float) $payment->amount,
                        'type' => $payment->payment_type ? PaymentType::tryFrom(strtolower($payment->payment_type))?->getLabel() : null,  // sul passivo è salvato il codice (MP05)
                        'note' => $payment->note,
                        'comparison' => $this->compareWithResidual($payment, $record),
                        'locked' => ($lock = \App\Services\RecordLocks::lockedByOther($payment)) ? \App\Services\RecordLocks::reason($lock, $payment) : null,  // in modifica da un altro utente: non si collega [Ticket 333]
                    ]),
                ]))
                ->modalSubmitAction(false)                                                      // il collegamento avviene cliccando il pagamento
                ->modalCancelActionLabel('Chiudi'),
            Actions\ActionGroup::make([
                Actions\Action::make('validate')
                    ->label('Valida fattura')
                    ->icon('fluentui-checkmark-starburst-20-o')
                    ->requiresConfirmation()
                    ->visible(fn ($record) => !$record?->pi_validation_id)
                    ->disabledWhenRecordLocked(fn (PassiveInvoice $record) => $record->missingItemsReason())     // disattivata se la fattura non ha voci, motivo nel tooltip [Ticket 327]
                    ->form([
                        Select::make('pi_validation_id')
                            ->label('')
                            ->placeholder('Da validare')
                            ->options(
                                PiValidation::orderBy('order', 'asc')
                                    ->pluck('name', 'id')
                                    ->toArray()
                            )
                            ->default(fn (PassiveInvoice $record) => $record->pi_validation_id),
                    ])
                    ->action(function (PassiveInvoice $record, $data) {
                        $record->update([
                            'pi_validation_id' => $data['pi_validation_id']
                        ]);

                        $this->dispatch('refreshPassivePayments');                                      // aggiorno la scheda Pagamenti (pulsante "Nuovo") [Ticket 284]
                    })
                    ->color(Color::rgb('rgb(51, 204, 51)')),
                Actions\Action::make('no_validate')
                    ->label('Annulla validazione')
                    ->icon('fluentui-dismiss-circle-20-o')
                    ->requiresConfirmation()
                    ->modalHeading('Conferma annullamento validazione')
                    ->modalDescription('Sei sicuro di voler annullare la validazione di questa fattura?') 
                    ->visible(fn ($record) => $record?->pi_validation_id)
                    ->action(function (PassiveInvoice $record) {
                        // Con pagamenti già imputati la fattura non può tornare "Da validare":
                        // resterebbero pagamenti su una fattura in uno stato che non ne consente l'inserimento
                        $paymentsCount = $record->passivePayments()->count();

                        if ($paymentsCount > 0) {
                            Notification::make()
                                ->title('Annullamento validazione non consentito')
                                ->body($paymentsCount === 1
                                    ? "Alla fattura è associato 1 pagamento. Per annullare la validazione è necessario prima eliminare il pagamento."
                                    : "Alla fattura sono associati {$paymentsCount} pagamenti. Per annullare la validazione è necessario prima eliminarli."
                                )
                                ->danger()
                                ->duration(8000)
                                ->send();

                            return;
                        }

                        $record->update([ 'pi_validation_id' => null ]);

                        $this->dispatch('refreshPassivePayments');                                      // aggiorno la scheda Pagamenti (pulsante "Nuovo") [Ticket 284]
                    })
                    ->color('danger'),
                // Aggiunge testo alla descrizione senza sbloccare la pagina: serve per le fatture
                // (Enel, Iliad, ...) il cui file non riporta il periodo di fatturazione [Ticket 278]
                Actions\Action::make('update_description')
                    ->label('Aggiorna descrizione')
                    ->icon('heroicon-o-pencil-square')
                    ->modalHeading('Aggiorna descrizione')
                    ->modalDescription('Il testo inserito viene aggiunto in coda alla descrizione della fattura.')
                    ->modalSubmitActionLabel('Aggiungi')
                    ->form([
                        Textarea::make('text')
                            ->label('Testo da aggiungere')
                            ->rows(4)
                            ->required(),
                    ])
                    ->action(function (PassiveInvoice $record, array $data) {
                        $current = trim((string) $record->description);
                        $text = trim($data['text']);

                        $record->update([
                            'description' => filled($current) ? $current . "\n" . $text : $text,   // a capo tra il testo esistente e quello nuovo
                        ]);

                        // Aggiorno solo il campo visualizzato: refreshFormData() riempirebbe di nuovo tutto il form
                        // dai dati già formattati (es. 'Totale pagato' = '1.234,56') e number_format() andrebbe in errore
                        $this->data['description'] = $record->description;

                        Notification::make()
                            ->title('Descrizione aggiornata')
                            ->success()
                            ->send();
                    })
                    ->color('info'),
                // Collega una nota di variazione alla fattura che rettifica, senza sbloccare la pagina:
                // serve quando l'XML della nota non riporta i dati della fattura collegata [Ticket 297]
                Actions\Action::make('link_parent')
                    ->label('Collega fattura stornata')
                    ->icon('heroicon-o-link')
                    ->visible(fn (PassiveInvoice $record) => DocType::with('docGroup')->where('name', $record->doc_type)->first()?->docGroup?->name === 'Note di variazione')
                    ->modalHeading('Collega fattura stornata')
                    ->modalDescription('Seleziona la fattura del fornitore a cui si riferisce la nota.')
                    ->modalSubmitActionLabel('Collega')
                    ->form([
                        Select::make('parent_id')
                            ->label('Fattura stornata')
                            ->options(fn (PassiveInvoice $record) => PassiveInvoice::query()
                                ->where('supplier_id', $record->supplier_id)
                                ->whereKeyNot($record->id)
                                ->whereHas('docType.docGroup', fn ($q) => $q->whereIn('name', ['Fatture', 'Autofatture']))
                                ->orderBy('invoice_date', 'desc')
                                ->get()
                                ->mapWithKeys(fn (PassiveInvoice $invoice) => [
                                    $invoice->id => "Fattura n. {$invoice->number} del {$invoice->invoice_date->format('d/m/Y')} - € " . number_format((float) $invoice->total, 2, ',', '.'),
                                ])
                                ->toArray())
                            ->default(fn (PassiveInvoice $record) => $record->parent_id)
                            ->searchable()
                            ->required()
                            // [Ticket 333] il collegamento ricalcola il totale note della fattura scelta e di quella collegata prima:
                            // non si fa se una delle due è in modifica da un altro utente (salvando riscriverebbe il totale vecchio)
                            ->rule(fn (PassiveInvoice $record) => function (string $attribute, $value, \Closure $fail) use ($record): void {
                                foreach (array_unique(array_filter([$value, $record->parent_id])) as $id) {
                                    if (($invoice = PassiveInvoice::find($id)) && ($lock = \App\Services\RecordLocks::lockedByOther($invoice))) {
                                        $which = (string) $id === (string) $record->parent_id && (string) $id !== (string) $value ? 'La fattura collegata finora' : 'La fattura scelta';
                                        $fail("{$which} (n. {$invoice->number}) è " . lcfirst(\App\Services\RecordLocks::reason($lock)) . ': non si può collegare la nota.');
                                        return;
                                    }
                                }
                            }),
                    ])
                    ->action(function (PassiveInvoice $record, array $data) {
                        $oldParent = $record->parent;

                        $record->update(['parent_id' => $data['parent_id']]);
                        $record->load('parent');

                        // ricalcolo il totale note della nuova fattura e, se è cambiata, di quella collegata prima
                        $record->parent?->recalculateNotesTotal();
                        if ($oldParent && $oldParent->id !== $record->parent_id) {
                            $oldParent->recalculateNotesTotal();
                        }

                        // aggiorno solo il campo visualizzato (vedi 'Aggiorna descrizione')
                        $this->data['parent_id'] = $record->parent_id;

                        Notification::make()
                            ->title('Nota collegata')
                            ->body("Fattura stornata: n. {$record->parent->number} del {$record->parent->invoice_date->format('d/m/Y')}")
                            ->success()
                            ->send();
                    })
                    ->color('info'),
                // Actions\DeleteAction::make()
                //     ->visible(fn (): bool => Auth::user()->isManager()),
            ])
            ->label('Operazioni')
            ->icon('heroicon-m-ellipsis-vertical')
            ->color('info')
            ->button(),
        ];
    }

    /**
     * L'utente può collegare i pagamenti anticipati se può creare o modificare i pagamenti
     */
    protected function canLinkAdvancePayments(): bool
    {
        return Auth::user()?->can('create', PassivePayment::class) || Auth::user()?->can('update', PassivePayment::class);
    }

    /**
     * Pagamenti anticipati (senza fattura) del fornitore della fattura, nell'azienda di sessione
     */
    protected function getAdvancePayments(PassiveInvoice $record): Collection
    {
        if (!$record->supplier_id) {
            return collect();
        }

        return PassivePayment::advance()
            ->where('company_id', $record->company_id)
            ->where('supplier_id', $record->supplier_id)
            ->orderBy('payment_date')
            ->get();
    }

    /**
     * Confronto tra l'importo del pagamento e il residuo della fattura, con la tolleranza sui pagamenti passivi
     * dell'azienda: 'equal' (verde), 'lower' (giallo) o 'higher' (rosso)
     */
    protected function compareWithResidual(PassivePayment $payment, PassiveInvoice $record): string
    {
        $difference = (float) $payment->amount - $record->residual;

        if (abs($difference) <= PassiveInvoice::paymentTolerance()) {
            return 'equal';
        }

        return $difference < 0 ? 'lower' : 'higher';
    }

    /**
     * Motivo per cui alla fattura non si può collegare un pagamento anticipato (null se si può):
     * - documento non pagabile (note di credito, autofatture, fatture estere da autofatturare);
     * - fattura già validata con uno stato diverso da 'Procedi'.
     * Le fatture non ancora validate vengono validate al collegamento.
     */
    protected function getAdvanceLinkBlockReason(PassiveInvoice $record): ?string
    {
        $payable = PassiveInvoice::whereKey($record->id)
            ->where('doc_type', '!=', 'TD04')
            ->payable()
            ->exists();
        if (!$payable) {
            return 'Il documento non è pagabile: non è possibile collegargli un pagamento.';
        }

        $validation = $record->piValidation;
        if ($validation && $validation->pi_validation_status !== PiValidationStatus::OK) {
            return "La fattura ha la validazione \"{$validation->name}\": non è possibile collegarle un pagamento.";
        }

        return null;
    }

    /**
     * Collega un pagamento anticipato alla fattura (aperta cliccando il pagamento nella modale 'advance_payments').
     * Se l'importo è diverso dal residuo chiede conferma. La fattura non ancora validata viene validata
     * con la voce 'Pagamento anticipato'.
     */
    public function linkAdvancePaymentAction(): Actions\Action
    {
        return Actions\Action::make('linkAdvancePayment')
            ->requiresConfirmation()
            ->modal(fn (array $arguments) => ($payment = PassivePayment::find($arguments['payment'] ?? null))
                && $this->compareWithResidual($payment, $this->record) !== 'equal')                  // conferma solo se l'importo è diverso dal residuo
            ->modalHeading('Conferma collegamento')
            ->modalDescription(function (array $arguments) {
                $payment = PassivePayment::find($arguments['payment'] ?? null);
                if (!$payment) {
                    return null;
                }
                $comparison = $this->compareWithResidual($payment, $this->record) === 'lower' ? 'inferiore' : 'superiore';
                return 'L\'importo del pagamento (€ ' . number_format((float) $payment->amount, 2, ',', '.') . ') è ' . $comparison
                    . ' al residuo della fattura (€ ' . number_format($this->record->residual, 2, ',', '.') . '). Collegare comunque il pagamento alla fattura?';
            })
            ->modalSubmitActionLabel('Collega')
            ->action(function (array $arguments) {
                /** @var PassiveInvoice $record */
                $record = $this->record;

                if (!$this->canLinkAdvancePayments()) {
                    return;
                }

                $payment = PassivePayment::advance()
                    ->where('company_id', $record->company_id)
                    ->where('supplier_id', $record->supplier_id)
                    ->find($arguments['payment'] ?? null);
                if (!$payment) {                                                                // già collegato nel frattempo o di un altro fornitore
                    Notification::make()
                        ->title('Pagamento non più disponibile')
                        ->body('Il pagamento non è più tra quelli anticipati del fornitore.')
                        ->danger()
                        ->send();
                    return;
                }

                if ($reason = $this->getAdvanceLinkBlockReason($record)) {
                    Notification::make()->title('Collegamento non consentito')->body($reason)->danger()->send();
                    return;
                }

                if ($lock = \App\Services\RecordLocks::lockedByOther($payment)) {                // pagamento aperto in modifica da un altro utente [Ticket 333]
                    Notification::make()->title('Collegamento non consentito')->body('Il pagamento è ' . lcfirst(\App\Services\RecordLocks::reason($lock, $payment)) . '.')->danger()->send();
                    return;
                }

                $validation = null;
                if (!$record->pi_validation_id) {                                               // fattura da validare: uso la voce 'Pagamento anticipato'
                    $validation = PiValidation::where('company_id', $record->company_id)
                        ->where('name', PiValidation::ADVANCE_PAYMENT)
                        ->where('pi_validation_status', PiValidationStatus::OK)
                        ->first();
                    if (!$validation) {
                        Notification::make()
                            ->title('Collegamento non eseguito')
                            ->body('Manca la voce di validazione "' . PiValidation::ADVANCE_PAYMENT . '" in stato Procedi (Tabelle > Validazioni fatture passive).')
                            ->danger()
                            ->persistent()
                            ->send();
                        return;
                    }
                }

                DB::transaction(function () use ($record, $payment, $validation) {
                    if ($validation) {
                        $record->update(['pi_validation_id' => $validation->id]);              // prima la validazione: il pagamento richiede una fattura validata [Ticket 284]
                    }
                    $payment->passive_invoice_id = $record->id;                                 // il modello aggiorna totale pagato e data ultimo pagamento della fattura
                    $payment->save();
                });

                Notification::make()
                    ->title('Pagamento collegato')
                    ->body('Pagamento del ' . $payment->payment_date?->format('d/m/Y') . ' di € ' . number_format((float) $payment->amount, 2, ',', '.')
                        . ' collegato alla fattura' . ($validation ? ', validata come "' . $validation->name . '"' : '') . '.')
                    ->success()
                    ->send();

                // ricarico la pagina: validazione, totali e scheda Pagamenti aggiornati
                $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $record]));
            });
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    /**
     * [Ticket 327] Senza voci (e con dovuto a zero) la fattura non si salva. Errore di validazione e non halt():
     * save() assorbe halt() e "Salva & nuovo" proseguirebbe verso la creazione
     */
    protected function beforeSave(): void
    {
        if ($reason = $this->getRecord()->fresh()->missingItemsReason()) {                          // dovuto riletto: le voci si salvano a parte
            Notification::make()
                ->title('Fattura non salvata')
                ->body($reason)
                ->danger()
                ->send();

            throw ValidationException::withMessages(['data.total' => $reason]);
        }
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                // Le voci documento sono incorporate nel form come componente Livewire e
                // portano con sé i modali, che sono a loro volta dei <form>: l'annidamento
                // non è valido e il browser chiude in anticipo il form della pagina,
                // lasciando fuori questo pulsante. L'id lo riassocia esplicitamente.
                ->formId('form')
                ->visible(fn($record) => !$record->downloaded)
                ->color('success'),
            $this->getSaveAndCreateAnotherFormAction()
                ->visible(fn($record) => !$record->downloaded),
            $this->getCancelFormAction(),
            $this->getResetFormAction(),
            $this->getDeleteFormAction()
                ->visible(fn($record) => !$record->downloaded)
                ->extraAttributes([
                    'class' => ' md:ml-auto md:w-auto ',
                ]),
        ];
    }

    /**
     * Salva il documento senza il rimando all'elenco e apre la creazione di uno nuovo.
     * Se la validazione fallisce, save() interrompe l'azione e il redirect non avviene.
     */
    protected function getSaveAndCreateAnotherFormAction(): Actions\Action
    {
        return Actions\Action::make('saveAndCreateAnother')
            ->label('Salva & nuovo')
            ->color('gray')
            ->keyBindings(['mod+shift+s'])
            ->authorize('create')
            ->action(function () {
                $this->save(shouldRedirect: false);

                $this->redirect($this->getResource()::getUrl('create'));
            });
    }

    protected function getDeleteFormAction()
    {
        return Actions\DeleteAction::make('delete')
                ->requiresConfirmation()
                // Se la fattura non è eliminabile (origine SdI, validazione o elementi
                // collegati) il modale spiega il motivo e non espone il pulsante di conferma.
                ->modalHeading(fn () => $this->getRecord()->isDeletable()
                    ? 'Conferma eliminazione documento'
                    : 'Documento non eliminabile')
                ->modalDescription(fn () => $this->getRecord()->getDeletionBlockReason()
                    ?? 'Sei sicuro di voler eliminare questo documento? Questa azione non può essere annullata.')
                ->modalSubmitAction(fn () => $this->getRecord()->isDeletable() ? null : false)
                ->modalSubmitActionLabel('Elimina')
                ->modalCancelActionLabel(fn () => $this->getRecord()->isDeletable() ? 'Annulla' : 'Chiudi')
                ->before(function (Actions\DeleteAction $action) {
                    $reason = $this->getRecord()->getDeletionBlockReason();

                    if ($reason) {
                        Notification::make()
                            ->title('Eliminazione non consentita')
                            ->body($reason)
                            ->danger()
                            ->persistent()
                            ->send();

                        $action->cancel();
                    }
                });
    }

    protected function getCancelFormAction(): Actions\Action
    {
        return Actions\Action::make('cancel')
            ->label('Indietro')
            ->color('gray')
            ->url(function () {
                if ($this->previousUrl && str($this->previousUrl)->contains('/passive-invoices?')) {
                    return $this->previousUrl;
                }
                return PassiveInvoiceResource::getUrl('index');
            });
    }

    protected function getResetFormAction(): Actions\Action
    {
        return Actions\Action::make('reset')
            ->label('Annulla')
            ->color('gray')
            ->action(function () {
                $this->data = $this->getRecord()->toArray();
                $this->fillForm();
            });
    }
}
