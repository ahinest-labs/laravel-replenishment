<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Contracts\ProductSupervisionExecutor;
use Asisnet\Replenishment\Models\ProductSupplier;
use Asisnet\Replenishment\Services\AdapterRegistry;
use Carbon\CarbonImmutable;
use RuntimeException;

/** Contrasta proveedores observados con la vinculación exacta de cada pareja en la base propia. */
final class MissingSupplierLink implements ProductSupervisionExecutor
{
    /** Meses aplicables a las versiones anteriores que carecen de período explícito. */
    public const DEFAULT_HISTORY_MONTHS = 6;

    /** @param AdapterRegistry $sources Fuentes de lectura configuradas por la instalación. @param ProductExclusions $exclusions Evaluación previa del maestro. */
    public function __construct(private AdapterRegistry $sources, private ProductExclusions $exclusions) {}

    /** Congela identidades, incluidas las seleccionadas que hayan desaparecido desde la configuración.
     * @param array $configuration Ámbito y selección de la versión. @return array Universo, límite y posición inicial. */
    public function prepare(array $configuration): array
    {
        $codes = $configuration['products'] ?? [];
        if ($configuration['scope'] === 'all') {
            $codes = [];
            foreach ($this->sources->resolve('supplier_evidence')->codePages(null) as $page) {
                array_push($codes, ...$page);
            }
        }
        sort($codes, SORT_STRING);
        return ['codes'=>$codes, 'upper_code'=>$codes ? end($codes) : null, 'after'=>null];
    }

    /** Lee el siguiente bloque cuando se agota la evidencia pendiente y clasifica sólo el producto actual.
     * @param array $configuration Versión congelada. @param array $checkpoint Universo y avance confirmado.
     * @param string $actor Solicitante. @param CarbonImmutable $day Día operativo de la ejecución.
     * @param callable $confirmStatistics Reservado a detectores de ventas.
     * @return array|null Resultado, evidencia y continuación, o fin del recorrido.
     * @throws RuntimeException Si una lectura omite códigos o contradice el cursor. */
    public function next(array $configuration, array $checkpoint, string $actor, CarbonImmutable $day, callable $confirmStatistics): ?array
    {
        $position = $checkpoint['continuation']['position'] ?? 0;
        $codes = $checkpoint['codes'];
        if (($codes[$position - 1] ?? null) !== $checkpoint['after']) {
            throw new RuntimeException('La posición del catálogo no corresponde al último producto confirmado.');
        }
        $code = $codes[$position] ?? null;
        if ($code === null) {
            return null;
        }
        $page = array_slice($codes, $position, ProductExclusions::PAGE_SIZE);
        $continuation = ['position'=>$position + 1, 'buffer'=>$checkpoint['continuation']['buffer'] ?? []];
        return $this->exclusions->screen($configuration, $checkpoint, $code, $page,
            fn ($allowed) => $this->observe($configuration, $code, $allowed, $continuation, $day), $continuation);
    }

    /** Lee evidencia histórica sólo para las identidades del bloque autorizadas por las exclusiones.
     * @param array $configuration Versión congelada. @param string $code Producto actual. @param array $batch Códigos autorizados.
     * @param array $continuation Posición siguiente y evidencia pendiente. @param CarbonImmutable $day Día operativo.
     * @return array Resultado individual y avance. @throws RuntimeException Ante una respuesta incompleta. */
    private function observe(array $configuration, string $code, array $batch, array $continuation, CarbonImmutable $day): array
    {
        $months = $configuration['history_months'] ?? self::DEFAULT_HISTORY_MONTHS;
        $from = $day->subMonthsNoOverflow($months)->toDateString();
        $until = $day->addDay()->toDateString();
        $period = ['history_months'=>$months, 'from'=>$from, 'until_exclusive'=>$until];
        $buffer = $continuation['buffer'];
        // Una observación pendiente anterior al ajuste debe leerse con la ventana de la versión.
        if (($buffer[$code]['history_period'] ?? null) !== $period) {
            $buffer = $this->sources->resolve('supplier_evidence')->evidence($batch, $from, $until);
            if (count($buffer) !== count($batch)) {
                throw new RuntimeException('La respuesta del ERP no coincide con el conjunto de productos solicitado.');
            }
            foreach ($batch as $expected) {
                if (!is_array($buffer[$expected]['suppliers'] ?? null) || !is_array($buffer[$expected]['diagnostics'] ?? null)) {
                    throw new RuntimeException('La fuente devolvió evidencia incompleta para '.$expected.'.');
                }
                $buffer[$expected]['history_period'] = $period;
            }
        }
        $observation = $buffer[$code];
        unset($buffer[$code]);
        $links = ProductSupplier::query()->useWritePdo()->where('product_id', $code)->get(['id','supplier_id','active'])->keyBy('supplier_id');
        $missing = 0;
        foreach ($observation['suppliers'] as &$supplier) {
            $link = $links->get($supplier['id']);
            $supplier['link_id'] = $link?->id;
            $supplier['link_status'] = $link === null ? 'missing_link' : ($link->active ? 'active_link' : 'inactive_link');
            $supplier['origin'] = $supplier['from_master'] ? ($supplier['documents'] ? 'both' : 'master') : 'history';
            if (!$link?->active) {
                $missing++;
            }
        }
        unset($supplier);
        $classification = $missing ? 'missing_supplier_link' : ($observation['suppliers'] && !$observation['diagnostics'] ? 'linked' : 'insufficient_data');
        return ['product_id'=>$code, 'classification'=>$classification,
            'evidence'=>$observation + ['product_id'=>$code,'operating_day'=>$day->toDateString(),'affected_pairs'=>$missing],
            'continuation'=>['position'=>$continuation['position'],'buffer'=>$buffer]];
    }
}
