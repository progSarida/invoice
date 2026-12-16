<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\Pages;

use App\Filament\Company\Resources\PassiveInvoiceResource;
use App\Models\DocType;
use App\Models\PassiveInvoice;
use App\Models\PiValidation;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Colors\Color;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

class EditPassiveInvoice extends EditRecord
{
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
        $previousIDoc = PassiveInvoice::where('id', '<', $currentDoc->id)->orderBy('id', 'desc')->first();
        // Successivo per ID: semplicemente ID maggiore
        $nextIDoc = PassiveInvoice::where('id', '>', $currentDoc->id)->orderBy('id', 'asc')->first();
        // Precedente per invoice_date: data precedente O stessa data con ID minore
        $previousDDoc = PassiveInvoice::where(function ($query) use ($currentDoc) {
                $query->where('invoice_date', '<', $currentDoc->invoice_date)
                    ->orWhere(function ($q) use ($currentDoc) {
                        $q->where('invoice_date', '=', $currentDoc->invoice_date)
                        ->where('id', '<', $currentDoc->id);
                    });
            })
            ->orderBy('invoice_date', 'desc')->orderBy('id', 'desc')->first();
        // Successivo per invoice_date: data successiva O stessa data con ID maggiore
        $nextDDoc = PassiveInvoice::where(function ($query) use ($currentDoc) {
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
                    $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $previousDDoc->id]));
                }),
            Actions\Action::make('next_d_doc')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDDoc) { return $nextDDoc;})
                ->action(function () use ($nextDDoc) {
                    $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $nextDDoc->id]));
                }),
            Actions\Action::make('previous_i_doc')
                ->label('Id prec.')
                ->color('gray')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousIDoc) { return $previousIDoc;})
                ->action(function () use ($previousIDoc) {
                    $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $previousIDoc->id]));
                }),
            Actions\Action::make('next_i_doc')
                ->label('Id succ.')
                ->color('gray')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextIDoc) { return $nextIDoc;})
                ->action(function () use ($nextIDoc) {
                    $this->redirect(PassiveInvoiceResource::getUrl('edit', ['record' => $nextIDoc->id]));
                }),
            Actions\ActionGroup::make([
                Actions\Action::make('validate')
                    ->label('Valida fattura')
                    ->icon('fluentui-checkmark-starburst-20-o')
                    ->requiresConfirmation()
                    ->visible(fn ($record) => !$record?->pi_validation_id)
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
                            ->required(),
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

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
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
