<style>
    /*
        Tabelle compatte in tutte le resource del pannello aziende [Ticket 271]: caratteri più piccoli e
        spaziature ridotte, perché le liste con molte colonne stiano nello schermo senza scrollbar orizzontale.
        Vale anche per il pannello dei filtri, che deve avere le stesse dimensioni della tabella.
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

    /*
        Pannello dei filtri delle tabelle: stesse dimensioni delle celle. Etichette, campi, select (anche
        quelle con ricerca), date, caselle e pulsanti hanno ciascuno la propria classe di dimensione
        di Filament, quindi il carattere va ridotto su tutti gli elementi del pannello.
    */
    /* valori della prima versione della tabella compatta (testo 0.75rem), più leggibili nei campi */
    .fi-panel-company .fi-ta-filters {
        row-gap: 0.75rem;
    }

    .fi-panel-company .fi-ta-filters-dropdown .fi-ta-filters {
        padding: 1rem;
    }

    .fi-panel-company .fi-ta-filters *:not(svg):not(path) {
        font-size: 0.75rem;
        line-height: 1rem;
    }

    .fi-panel-company .fi-ta-filters .fi-fo-component-ctn {
        gap: 0.75rem;
    }

    .fi-panel-company .fi-ta-filters .fi-fo-field-wrp > div {
        row-gap: 0.375rem;
    }

    .fi-panel-company .fi-ta-filters .fi-input,
    .fi-panel-company .fi-ta-filters .fi-select-input {
        padding-top: 0.375rem;
        padding-bottom: 0.375rem;
        padding-inline-start: 0.5rem;
    }

    .fi-panel-company .fi-ta-filters .choices__inner {
        padding-top: 0.375rem;
        padding-bottom: 0.375rem;
        padding-inline-start: 0.5rem;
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
