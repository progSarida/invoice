<?php

namespace App\Console\Commands;

use App\Services\AndxorSoapService;
use DOMDocument;
use Illuminate\Console\Command;
use SoapClient;
use Throwable;

/**
 * Comando TEMPORANEO di diagnosi per l'errore
 * "SOAP-ERROR: Parsing Schema: can't import schema from '...xmldsig-core-schema.xsd',
 * missing 'targetNamespace'" che si presenta solo sul server (Laravel Cloud).
 *
 * Verifica versione di libxml, presenza della copia locale dello schema xmldsig
 * e creazione del SoapClient con lo schema senza DOCTYPE (copia locale) e con
 * l'originale di w3.org (con DOCTYPE). Da rimuovere una volta individuata la causa.
 */
class DiagnosticaSoapAndxor extends Command
{
    protected $signature = 'andxor:diagnostica-soap';

    protected $description = 'Diagnosi temporanea della creazione del client SOAP Andxor (schema xmldsig)';

    private const XMLDSIG_URL = 'http://www.w3.org/TR/2002/REC-xmldsig-core-20020212/xmldsig-core-schema.xsd';

    public function handle(): int
    {
        $wsdl = config('services.andxor.wsdl_url');

        $this->line('PHP ' . PHP_VERSION . ' - libxml ' . LIBXML_DOTTED_VERSION);
        $this->line('WSDL: ' . $wsdl);

        // Copia locale dello schema (quella usata da AndxorSoapService)
        $locale = resource_path('xsd/xmldsig-core-schema.xsd');
        if (! is_file($locale)) {
            $this->error('Copia locale MANCANTE: ' . $locale);
        } else {
            $contenuto = file_get_contents($locale);
            $this->line('Copia locale presente, contiene DOCTYPE: ' . (str_contains($contenuto, '<!DOCTYPE') ? 'si' : 'no'));
        }

        // Originale di w3.org, con DOCTYPE, salvato in un file temporaneo
        $originale = sys_get_temp_dir() . '/xmldsig-core-schema-originale.xsd';
        $scaricato = @file_get_contents(self::XMLDSIG_URL);
        if ($scaricato === false) {
            $this->error('Download dello schema originale da w3.org fallito');
            $originale = null;
        } else {
            file_put_contents($originale, $scaricato);
            $this->line('Schema originale scaricato da w3.org: ' . strlen($scaricato) . ' byte, inizio: ' . json_encode(substr($scaricato, 0, 60)));
        }

        $this->newLine();

        $varianti = ['copia locale (senza DOCTYPE)' => $locale];
        if ($originale) {
            $varianti['originale w3.org (con DOCTYPE)'] = $originale;
        }

        foreach ($varianti as $nome => $file) {
            $this->info("== {$nome}");
            $this->line('  targetNamespace letto con DOMDocument: ' . $this->targetNamespace($file));
            $this->line('  SoapClient: ' . $this->provaSoapClient($wsdl, $file, $urlLoader));
            $this->line('  URL passati al loader: ' . count($urlLoader) . ' (' . implode(', ', array_map('basename', $urlLoader)) . ')');
        }

        // Prova finale con il service reale, cosi come lo usano i job
        $this->newLine();
        $this->info('== AndxorSoapService');
        try {
            new AndxorSoapService();
            $this->line('  OK');
        } catch (Throwable $e) {
            $this->line('  ERRORE: ' . $e->getMessage());
        }

        return self::SUCCESS;
    }

    /**
     * Valore di targetNamespace dell'elemento radice, letto con le opzioni predefinite di DOMDocument.
     */
    private function targetNamespace(string $file): string
    {
        $dom = new DOMDocument();
        if (! @$dom->load($file)) {
            return 'file non leggibile';
        }

        $root = $dom->documentElement;

        return $root && $root->hasAttribute('targetNamespace')
            ? $root->getAttribute('targetNamespace')
            : 'ASSENTE';
    }

    /**
     * Crea un SoapClient facendo leggere lo schema xmldsig dal file indicato;
     * in $urlLoader restituisce gli URL passati al loader di libxml.
     */
    private function provaSoapClient(string $wsdl, string $file, ?array &$urlLoader): string
    {
        $urlLoader = [];

        libxml_set_external_entity_loader(function ($public, $system, $context) use ($file, &$urlLoader) {
            $urlLoader[] = $system;

            return $system === self::XMLDSIG_URL ? $file : $system;
        });

        try {
            new SoapClient($wsdl, ['cache_wsdl' => \WSDL_CACHE_NONE, 'soap_version' => SOAP_1_1]);

            return 'OK';
        } catch (Throwable $e) {
            return 'ERRORE: ' . $e->getMessage();
        } finally {
            libxml_set_external_entity_loader(null);
        }
    }
}
