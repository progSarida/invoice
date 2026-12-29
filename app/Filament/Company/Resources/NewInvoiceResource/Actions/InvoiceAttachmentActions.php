<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\Actions;

use Filament\Actions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Caricamento ed eliminazione degli allegati della fattura (cartella invoices/attachments/{id}).
 * Spostate dalla pagina di visualizzazione per usarle anche nella pagina di modifica, da cui la
 * fattura viene inviata allo SDI con i suoi allegati [Ticket 331].
 */
class InvoiceAttachmentActions
{
    public static function upload(): Actions\Action
    {
        return Actions\Action::make('addFile')
            ->label('Carica allegati')
            ->icon('heroicon-o-document-arrow-up')
            ->color('info')
            ->disabledWhenRecordLocked()                            // disabilitato se in modifica da un altro utente [Ticket 333]
            ->modalSubmitActionLabel('Carica')
            ->modalWidth('lg')
            ->form([
                FileUpload::make('attachments')
                    ->label('Seleziona File')
                    ->multiple()
                    ->disk(fn() => config('filesystems.default'))   // closure = runtime
                    ->directory(fn($record) => 'invoices/attachments/' . $record->id)
                    ->getUploadedFileNameForStorageUsing(function ($file, $record) {
                        $filename  = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                        $extension = $file->getClientOriginalExtension();
                        $finalName = $filename . '.' . $extension;
                        $disk      = config('filesystems.default');
                        $basePath  = 'invoices/attachments/' . $record->id;
                        $counter   = 1;
                        while (Storage::disk($disk)->exists($basePath . '/' . $finalName)) {
                            $finalName = $filename . '_' . $counter . '.' . $extension;
                            $counter++;
                        }
                        return $finalName;
                    })
                    ->required(),
            ])
            ->action(function (array $data, $record) {
                Notification::make()
                    ->title('Caricamento completato')
                    ->body('I file sono stati caricati correttamente.')
                    ->success()
                    ->send();
            });
    }

    public static function delete(): Actions\Action
    {
        return Actions\Action::make('subFile')
            ->label('Elimina allegati')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->disabledWhenRecordLocked()                            // disabilitato se in modifica da un altro utente [Ticket 333]
            ->form([
                Select::make('files_to_delete')
                    ->label('Seleziona i file da eliminare')
                    ->multiple()                                     // <-- multiplo
                    ->options(function ($record) {
                        if (!$record || !$record->id) {
                            return [];
                        }

                        $basePath = 'invoices/attachments/' . $record->id;
                        $files = Storage::files($basePath);

                        return collect($files)->mapWithKeys(function ($file) {
                            return [$file => basename($file)];
                        })->toArray();
                    })
                    ->required()
                    ->native(false)
                    ->searchable(),
            ])
            ->requiresConfirmation()
            ->modalHeading('Elimina allegati')
            ->modalDescription('Questa azione non può essere annullata.')
            ->modalSubmitActionLabel('Elimina')
            ->modalCancelActionLabel('Annulla')
            ->action(function (array $data) {
                $files = $data['files_to_delete'] ?? [];
                if (!is_array($files)) {
                    $files = [$files];
                }

                $deleted = [];
                $notFound = [];

                foreach ($files as $file) {
                    if (Storage::exists($file)) {
                        Storage::delete($file);
                        $deleted[] = basename($file);
                    } else {
                        $notFound[] = basename($file);
                    }
                }

                if (!empty($deleted)) {
                    Notification::make()
                        ->title('File eliminati: ' . count($deleted))
                        ->body(implode(', ', $deleted))
                        ->success()
                        ->send();
                }

                if (!empty($notFound)) {
                    Notification::make()
                        ->title('File non trovati: ' . count($notFound))
                        ->body(implode(', ', $notFound))
                        ->warning()
                        ->send();
                }
            });
    }
}
