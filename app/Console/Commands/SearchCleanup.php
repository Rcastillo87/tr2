<?php

namespace App\Console\Commands;

use App\Services\SearchResultsCleaner;
use Illuminate\Console\Command;

/**
 * p149 (D-86, dueño 05-dic: «no quiero data en desuso»): limpia búsquedas que ya no se ven en «Resultados de búsqueda»:
 * tapadas (una más nueva de la misma estrategia volvió a probar todas sus monedas y temporalidades), fallidas o
 * canceladas de más de un día, filas bajo los mínimos de D-89 (+16 % y 45 operaciones; p153) y, con --pausadas, las de
 * estrategias pausadas. Respaldo JSON completo antes de borrar
 * (storage/app/search_backups) y registro de cada fila en param_search_deletions. Backtests, Paper y Real no se tocan.
 * Lo corre p149_instalar.sh una vez (con --pausadas); después, cada búsqueda que termina limpia las tapadas de su estrategia.
 */
class SearchCleanup extends Command
{
    protected $signature = 'search:limpiar {--pausadas : también las búsquedas de estrategias pausadas}';

    protected $description = 'Borra búsquedas tapadas, fallidas viejas y (opcional) de estrategias pausadas, con respaldo y registro';

    public function handle(SearchResultsCleaner $cleaner): int
    {
        $out = $cleaner->purge(null, (bool) $this->option('pausadas'));
        $this->line(sprintf('tapadas %d · pausadas %d · fallidas o canceladas %d · filas bajo los mínimos %d · filas registradas %d · respaldo %s',
            $out['tapada'], $out['pausada'], $out['failed'], $out['bajo_minimo'], $out['rows'], $out['backup'] ?? '(nada que borrar)'));

        return self::SUCCESS;
    }
}
