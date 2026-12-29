<?php

namespace App\Providers;

use App\Models\User;
use App\Responses\SsoLogoutResponse;
use Filament\Events\TenantSet;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Filament\Http\Responses\Auth\LogoutResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Number;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(LogoutResponse::class, SsoLogoutResponse::class);

        // Export XLSX: importi e date come numeri/date veri di Excel invece che testo (Ticket 266)
        $this->app->bind(\Filament\Actions\Exports\Jobs\CreateXlsxFile::class, \App\Filament\Exports\Jobs\CreateXlsxFile::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // L'helper Number ha una lingua propria, fissata a 'en' dal framework: senza questa riga
        // i conteggi in calce alle tabelle di Filament separano le migliaia con la virgola
        Number::useLocale(Config::get('app.locale'));

        // memorizza l'ultima azienda usata, per riaprirla al prossimo ingresso nel pannello aziende [Ticket 236]
        // (l'evento scatta a ogni richiesta del pannello: si scrive solo quando l'azienda cambia)
        Event::listen(TenantSet::class, function (TenantSet $event): void {
            $user = $event->getUser();
            $companyId = $event->getTenant()->getKey();

            if ($user instanceof User && (int) $user->latest_company_id !== (int) $companyId) {
                $user->forceFill(['latest_company_id' => $companyId])->saveQuietly();
            }
        });

        // ->disabledWhenRecordLocked(): pulsante disabilitato, con il motivo nel tooltip, se il record è in modifica da un altro utente [Ticket 333]
        // foreach ([\Filament\Actions\Action::class, \Filament\Tables\Actions\Action::class] as $actionClass) {
        foreach ([\Filament\Actions\Action::class, \Filament\Tables\Actions\Action::class, \Filament\Tables\Actions\BulkAction::class] as $actionClass) {     // anche le azioni massive (es. elimina pagamenti selezionati)
            // $actionClass::macro('disabledWhenRecordLocked', function () {
            //     return \App\Services\RecordLocks::guardAction($this);
            // });
            $actionClass::macro('disabledWhenRecordLocked', function (?\Closure $extraReason = null) {      // $extraReason: altro motivo di blocco, ricevuto il record
                return \App\Services\RecordLocks::guardAction($this, $extraReason);
            });
        }

        FileUpload::configureUsing(function (FileUpload $component): void {

                $diskName = $component->getDiskName() ?? Config::get('filesystems.default');
                $diskConfig = Config::get("filesystems.disks.{$diskName}");

                if (
                    $diskConfig &&
                    ($diskConfig['driver'] ?? '') === 's3' &&
                    empty($diskConfig['url'])
                ) {
                    $component->visibility('private');
                }
            });
    }
}
