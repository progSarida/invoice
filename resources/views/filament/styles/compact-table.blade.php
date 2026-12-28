<style>
    /*
        Tabelle compatte in tutte le resource del pannello aziende [Ticket 271]: caratteri più piccoli e
        spaziature ridotte, perché le liste con molte colonne stiano nello schermo senza scrollbar orizzontale.
        Le tabelle di Filament non accettano una classe propria, quindi lo stile parte dalla classe che
        Filament mette sul body del pannello (fi-panel-company). Caricato da CompanyPanelProvider.
        Valori di Filament: testo 0.875rem, celle 0.75rem x 1rem, intestazioni 0.75rem x 0.875rem.
    */

    /* intestazioni di colonna */
    .fi-panel-company .fi-ta-header-cell {
        padding: 0.375rem 0.25rem;
    }

    .fi-panel-company .fi-ta-header-cell-label {
        font-size: 0.6875rem;
        line-height: 0.875rem;
    }

    .fi-panel-company .fi-ta-header-cell-sort-icon {
        width: 0.875rem;
        height: 0.875rem;
    }

    /* lente della ricerca veloce nelle intestazioni (SearchLabel ha la dimensione nello stile in linea) */
    .fi-panel-company .fi-ta-header-cell-label svg {
        width: 0.75rem !important;
        height: 0.75rem !important;
    }

    /* celle: testo, icone, colonne editabili, azioni e caselle di selezione */
    .fi-panel-company .fi-ta-text:not(.fi-ta-text-summary),
    .fi-panel-company .fi-ta-icon,
    .fi-panel-company .fi-ta-color,
    .fi-panel-company .fi-ta-text-input,
    .fi-panel-company .fi-ta-actions-cell > div,
    .fi-panel-company .fi-ta-selection-cell > div {
        padding: 0.375rem 0.25rem;
    }

    .fi-panel-company .fi-ta-text-item-label {
        font-size: 0.6875rem;
        line-height: 0.875rem;
    }

    .fi-panel-company .fi-ta-actions {
        gap: 0.25rem;
    }

    .fi-panel-company .fi-ta-actions .fi-link,
    .fi-panel-company .fi-ta-actions .fi-btn {
        font-size: 0.6875rem;
    }

    /* righe dei totali */
    .fi-panel-company .fi-ta-text-summary,
    .fi-panel-company .fi-ta-icon-count-summary,
    .fi-panel-company .fi-ta-range-summary,
    .fi-panel-company .fi-ta-values-summary,
    .fi-panel-company .fi-ta-summary-row-heading,
    .fi-panel-company .fi-ta-summary-header-cell {
        padding: 0.375rem 0.25rem;
        font-size: 0.6875rem;
        line-height: 0.875rem;
    }
</style>
