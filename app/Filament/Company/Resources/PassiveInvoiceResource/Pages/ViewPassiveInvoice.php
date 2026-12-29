<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\Pages;

use App\Filament\Support\ScrollsFilteredNavigation;
use App\Filament\Company\Resources\PassiveInvoiceResource;
use App\Models\DocType;
use App\Models\PassiveInvoice;
use App\Models\PiValidation;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Colors\Color;
use Illuminate\Contracts\Support\Htmlable;

class ViewPassiveInvoice extends ViewRecord
{
    // scorrimento prec./succ. limitato all'elenco filtrato [Ticket 182, 184]
    use ScrollsFilteredNavigation;

    protected static string $resource = PassiveInvoiceResource::class;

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
            Actions\Action::make('back')
                ->label('Indietro')
                ->url($this->getResource()::getUrl('index'))
                ->color('gray'),
            // Scorrimento fatture
            Actions\Action::make('previous_d_doc')
                ->label('Data prec.')
                ->color('info')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousDDoc) { return $previousDDoc;})
                ->action(function () use ($previousDDoc) {
                    $this->redirect(PassiveInvoiceResource::getUrl('view', ['record' => $previousDDoc->id]));
                }),
            Actions\Action::make('next_d_doc')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDDoc) { return $nextDDoc;})
                ->action(function () use ($nextDDoc) {
                    $this->redirect(PassiveInvoiceResource::getUrl('view', ['record' => $nextDDoc->id]));
                }),
            Actions\Action::make('previous_i_doc')
                ->label('Id prec.')
                ->color('gray')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousIDoc) { return $previousIDoc;})
                ->action(function () use ($previousIDoc) {
                    $this->redirect(PassiveInvoiceResource::getUrl('view', ['record' => $previousIDoc->id]));
                }),
            Actions\Action::make('next_i_doc')
                ->label('Id succ.')
                ->color('gray')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextIDoc) { return $nextIDoc;})
                ->action(function () use ($nextIDoc) {
                    $this->redirect(PassiveInvoiceResource::getUrl('view', ['record' => $nextIDoc->id]));
                }),
            Actions\ActionGroup::make([
                // Actions\Action::make('validate')
                //     ->label('Valida fattura')
                //     ->icon('fluentui-checkmark-starburst-20-o')
                //     ->requiresConfirmation()
                //     ->form([
                //         Select::make('pi_validation_id')
                //             ->label('')
                //             ->placeholder('Da validare')
                //             ->options(
                //                 PiValidation::orderBy('order', 'asc')
                //                     ->pluck('name', 'id')
                //                     ->toArray()
                //             )
                //             ->default(fn (PassiveInvoice $record) => $record->pi_validation_id),
                //     ])
                //     ->action(function (PassiveInvoice $record, $data) {
                //         $record->update([
                //             'pi_validation_id' => $data['pi_validation_id']
                //         ]);
                //     })
                //     ->color(Color::rgb('rgb(51, 204, 51)')),
                // Actions\EditAction::make(),
                Actions\EditAction::make()
                    ->disabledWhenRecordLocked(),           // disabilitato se il record è in modifica da un altro utente [Ticket 333]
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
}
