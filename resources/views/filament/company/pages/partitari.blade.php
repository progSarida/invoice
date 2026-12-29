{{-- [Ticket 302] Partitari: due schede (Clienti, Fornitori) larghe metà pagina ciascuna, ognuna con il suo modulo e il suo pulsante Stampa.
     Entrambi i moduli restano nella pagina (quello della scheda non scelta è solo nascosto), così i valori si conservano passando da una scheda all'altra. --}}
<x-filament-panels::page>
    <div class="flex flex-col gap-y-4">
        <x-filament::tabs style="width: 100%;">
            @if ($this::canClients())
                <x-filament::tabs.item
                    :active="$activeTab === 'clients'"
                    wire:click="$set('activeTab', 'clients')"
                    icon="heroicon-o-user-group"
                    style="flex: 1 1 0%;"
                >
                    Clienti
                </x-filament::tabs.item>
            @endif

            @if ($this::canSuppliers())
                <x-filament::tabs.item
                    :active="$activeTab === 'suppliers'"
                    wire:click="$set('activeTab', 'suppliers')"
                    icon="heroicon-o-truck"
                    style="flex: 1 1 0%;"
                >
                    Fornitori
                </x-filament::tabs.item>
            @endif
        </x-filament::tabs>

        @if ($this::canClients())
            <div @style(['display: none' => $activeTab !== 'clients'])>
                <x-filament::section>
                    {{ $this->clientForm }}

                    <div class="mt-4 flex justify-end">
                        {{ $this->printClientsAction }}
                    </div>
                </x-filament::section>
            </div>
        @endif

        @if ($this::canSuppliers())
            <div @style(['display: none' => $activeTab !== 'suppliers'])>
                <x-filament::section>
                    {{ $this->supplierForm }}

                    <div class="mt-4 flex justify-end">
                        {{ $this->printSuppliersAction }}
                    </div>
                </x-filament::section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
