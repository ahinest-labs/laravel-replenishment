<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Contracts\ProductSupervisionExecutor;
use Asisnet\Replenishment\DTO\InventoryParameterData;
use Asisnet\Replenishment\Models\{Policy, ProductSupplier};
use Asisnet\Replenishment\Services\{AdapterRegistry, AvailabilityQuery, GenerationFailure, GenerationStatistics, PolicyDrivenPlanningService};
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;


/** Observa niveles actuales y conserva la proyección del planificador para cada producto elegible. */
final class ReplenishmentNeeded implements ProductSupervisionExecutor
{
    /** Recibe los servicios de lectura del consumidor y el motor común de políticas.
     * @param AdapterRegistry $sources Contratos ERP. @param AvailabilityQuery $availability Disponibilidad normalizada.
     * @param PolicyDrivenPlanningService $planner Planificador sin publicación de propuestas. @param GenerationStatistics $statistics Preparación comercial compartida.
     * @param CommercialScope $commercial Selección y maestros vigentes. @param ProductExclusions $exclusions Evaluación previa del maestro. */
    public function __construct(private AdapterRegistry $sources, private AvailabilityQuery $availability, private PolicyDrivenPlanningService $planner, private GenerationStatistics $statistics, private CommercialScope $commercial, private ProductExclusions $exclusions)
    {
    }

    /** Fija la política activa y excluye relaciones creadas después del inicio.
     * @param array $configuration Configuración congelada. @return array Contexto del recorrido.
     * @throws \InvalidArgumentException Si faltan una política activa explícita o el destino lógico. */
    public function prepare(array $configuration): array
    {
        [$supplier, $policy] = $this->commercial->resolve($configuration);
        $location = config('replenishment.supervision_location');
        if (!is_string($location) || trim($location) === '') {
            throw new \InvalidArgumentException('Configure la ubicación lógica de supervisión.');
        }
        $codes = $configuration['scope'] === 'selected' ? $configuration['products'] : $this->commercial->eligible($supplier);
        sort($codes, SORT_STRING);
        return ['policy' => $policy->getAttributes(), 'location' => $location, 'supplier' => $supplier,
            'codes' => $codes, 'after' => null];
    }

    /** Observa un producto distinto del ámbito, sin elegir arbitrariamente entre proveedores.
     * @param array $configuration Versión de programación. @param array $checkpoint Política, límite y cursor.
     * @param string $actor Autor de la ejecución. @param CarbonImmutable $today Día operativo fijado al inicio.
     * @param callable $confirmStatistics Vincula la publicación bajo la reserva vigente. @return array|null Observación o fin de recorrido.
     * @throws \Throwable Ante fallos técnicos de los orígenes de lectura. */
    public function next(array $configuration, array $checkpoint, string $actor, CarbonImmutable $today, callable $confirmStatistics): ?array
    {
        if (isset($checkpoint['upper_id'])) {
            // Las ejecuciones anteriores conservan el orden de la base, su límite de vínculos y su cursor.
            [$supplier] = $this->commercial->resolve($configuration);
            $links = ProductSupplier::query()->useWritePdo()->where('active', true)->where('supplier_id', $supplier)
                ->where('id', '<=', $checkpoint['upper_id']);
            if ($configuration['scope'] === 'selected') {
                $links->whereIn('product_id', $configuration['products']);
            }
            if ($checkpoint['after'] !== null) {
                $links->where('product_id', '>', $checkpoint['after']);
            }
            $code = $links->orderBy('product_id')->value('product_id');
            $page = [$code];
        } else {
            $supplier = $checkpoint['supplier'];
            $page = $this->upcoming($checkpoint['codes'], $checkpoint['after']);
            $code = $page[0] ?? null;
        }
        if ($code === null) {
            return null;
        }
        return $this->exclusions->screen($configuration, $checkpoint, $code, $page,
            fn () => $this->observe($configuration, $checkpoint, $supplier, $code, $actor, $today, $confirmStatistics));
    }

    /** Analiza el candidato autorizado mediante los servicios comerciales existentes.
     * @param array $configuration Versión congelada. @param array $checkpoint Ámbito y avance.
     * @param string $supplier Proveedor. @param string $code Producto. @param string $actor Solicitante.
     * @param CarbonImmutable $today Día operativo. @param callable $confirmStatistics Confirmación bajo reserva.
     * @return array Clasificación y evidencia individual. @throws \Throwable Ante un fallo del origen. */
    private function observe(array $configuration, array $checkpoint, string $supplier, string $code, string $actor, CarbonImmutable $today, callable $confirmStatistics): array
    {
        $candidates = ProductSupplier::purchaseCandidates()->useWritePdo();
        if (isset($checkpoint['upper_id'])) {
            $candidates->where('id', '<=', $checkpoint['upper_id']);
        }
        $relation = $candidates->where('supplier_id', $supplier)->where('product_id', $code)->first();
        $revision = $relation?->purchasePresentationId();
        if ($revision === null) {
            return ['product_id' => $code, 'classification' => 'excluded', 'evidence' => [
                'supplier_id' => $supplier, 'policy_id' => $checkpoint['policy']['id'], 'operating_day' => $today->toDateString(),
                'limitations' => ['El producto dejó de tener un vínculo activo con una presentación comprable única.']]];
        }
        $policy = (new Policy())->newFromBuilder($checkpoint['policy']);
        $location = $checkpoint['location'];
        $issues = [];
        $prepared = $checkpoint['statistics'] ?? null;
        if (($prepared['product_id'] ?? null) !== $code) {
            try {
                $prepared = ['product_id' => $code] + $this->statistics->prepareProduct($code, $location, $policy->analysis_days, $today, 'force_refresh', null,
                    fn (array $data) => $confirmStatistics(['product_id' => $code] + $data));
            } catch (GenerationFailure $error) {
                if (!in_array($error->reason, ['product_missing', 'unit_incompatible'], true)) {
                    throw $error;
                }
                $prepared = ['product_id' => $code, 'origin' => 'unavailable', 'sales_run_id' => null, 'reason' => $error->reason];
                $issues[] = $error->getMessage();
            }
        }
        $salesRunId = $prepared['sales_run_id'];
        $pin = $prepared['origin'] === 'legacy' ? null : ($salesRunId ?? 0);
        $fingerprint = $prepared['legacy_fingerprint'] ?? null;
        $plan = [];
        if ($prepared['origin'] !== 'unavailable') {
            try {
                $options = $configuration['planning_options'] ?? [];
                $safetyUnit = $options['safety_unit'] ?? null;
                unset($options['safety_unit']);
                $options['presentation_id'] = $revision;
                $positiveSafety = isset($options['safety_units']) && BigDecimal::of($options['safety_units'])->isPositive();
                if ($positiveSafety && $this->sources->resolve('products')->find($code)?->stockUnit !== $safetyUnit) {
                    throw new \InvalidArgumentException('La unidad actual difiere de la autorizada para la seguridad manual.');
                }
                $plan = $this->planner->analyze($relation, $policy, $location, $today, $options, $actor, $pin, $fingerprint);
                if ($positiveSafety && $plan['base_unit'] !== $safetyUnit) {
                    throw new \InvalidArgumentException('La unidad actual difiere de la autorizada para la seguridad manual.');
                }
                $window = $plan['demand_evidence']['window'];
                $profileMatches = $prepared['origin'] === 'outside_cutoff'
                    ? $window['status'] === 'outside_cutoff'
                    : ($window['profile_hash'] ?? null) === ($prepared['profile_hash'] ?? null);
                if (!$profileMatches || $prepared['unit'] !== $plan['base_unit'] || ($window['run_id'] ?? null) !== $salesRunId) {
                    throw new GenerationFailure('profile_incompatible', 'La planificación ya no corresponde a la preparación confirmada.', true);
                }
            } catch (\InvalidArgumentException $error) {
                $plan = [];
                $issues[] = $error->getMessage();
            } catch (GenerationFailure $error) {
                if ($error->retryable) {
                    throw $error;
                }
                $plan = [];
                $issues[] = $error->getMessage();
            }
        }
        if ($plan) {
            $stock = $plan['availability'];
            $unit = $plan['base_unit'];
        } else {
            $product = $this->sources->resolve('products')->find($code);
            $unit = $product?->stockUnit;
            try {
                $available = $this->availability->forProduct($code, $location);
            } catch (\InvalidArgumentException $error) {
                $issues[] = $error->getMessage();
                $available = null;
            }
            $stock = $available ? array_replace(get_object_vars($available), ['observedAt' => $available->observedAt?->format(DATE_ATOM)]) : null;
        }
        try {
            $parameters = $this->sources->resolve('inventory_parameters')->read([$code])[$code] ?? null;
        } catch (\InvalidArgumentException $error) {
            $issues[] = $error->getMessage();
            $parameters = null;
        }
        if (isset($stock['observedAt']) && !CarbonImmutable::parse($stock['observedAt'])->setTimezone($today->timezone)->isSameDay($today)) {
            throw new \InvalidArgumentException('La observación de inventario de '.$code.' pertenece a otro día operativo.');
        }
        $result = $this->classify($code, $unit, $stock, $parameters, $plan, $today, $issues);
        $result['evidence'] += ['statistics_preparation' => $prepared, 'sales_run_id' => $salesRunId,
            'operating_day' => $today->toDateString(), 'timezone' => $today->timezoneName, 'location_id' => $location, 'policy_id' => $policy->id, 'supplier_id' => $relation->supplier_id,
            'relation_ids' => [$relation->id], 'planning_options' => $configuration['planning_options'] ?? [], 'product_name' => $plan['product_name'] ?? $parameters?->description, 'observed_at' => CarbonImmutable::now($today->timezone)->toIso8601String()];
        return $result;
    }

    /** Avanza tras el último código confirmado en el conjunto ordenado al inicio.
     * @param array $codes Códigos exactos. @param string|null $after Cursor confirmado.
     * @return string[] Bloque a partir de la siguiente identidad. */
    private function upcoming(array $codes, ?string $after): array
    {
        $low = 0;
        $high = count($codes);
        while ($low < $high && $after !== null) {
            $mid = intdiv($low + $high, 2);
            if (strcmp($codes[$mid], $after) <= 0) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        return array_slice($codes, $low, ProductExclusions::PAGE_SIZE);
    }

    /** Distingue señales positivas, negativas y desconocidas usando magnitudes exactas del motor.
     * @param string $code Identidad del producto. @param string|null $unit Unidad base observada.
     * @param array|null $stock Desglose del servicio de disponibilidad. @param InventoryParameterData|null $parameters Fotografía ERP.
     * @param array $plan Evidencia íntegra del planificador. @param CarbonImmutable $today Día operativo.
     * @param array $issues Limitaciones de lectura comercial. @return array Resultado y evidencia individual. */
    public function classify(string $code, ?string $unit, ?array $stock, ?InventoryParameterData $parameters, array $plan, CarbonImmutable $today, array $issues = []): array
    {
        $observed = isset($stock['observedAt']) ? CarbonImmutable::parse($stock['observedAt'])->setTimezone($today->timezone) : null;
        $current = $observed && $observed->isSameDay($today);
        $available = $current && isset($stock['available']) ? BigDecimal::of($stock['available']) : null;
        $sameUnit = $parameters && $parameters->product === $code && $unit !== null && $unit !== '' && $parameters->unit === $unit;
        $minimum = $sameUnit ? $parameters->values['minimum'] : null;
        $point = $sameUnit ? $parameters->values['reorder_point'] : null;
        $required = $plan['balance']['required'] ?? null;
        $end = $plan['projected_stock_at_end_without_purchase'] ?? null;
        $signals = [
            'stockout' => $current && isset($stock['onHand']) ? BigDecimal::of($stock['onHand'])->isLessThanOrEqualTo(0) : null,
            'below_minimum' => $available !== null && $minimum !== null && !BigDecimal::of($minimum)->isNegative() ? $available->isLessThan($minimum) : null,
            'reorder_point_reached' => $available !== null && $point !== null && !BigDecimal::of($point)->isNegative() ? $available->isLessThanOrEqualTo($point) : null,
            'projected_purchase' => $required !== null ? BigDecimal::of($required)->isPositive() :
                ($end !== null && BigDecimal::of($end)->isNegative() ? true : null),
        ];
        if (!$sameUnit) {
            $issues[] = 'Falta la fotografía de parámetros en la unidad del producto.';
        }
        $unknown = array_keys($signals, null, true);
        $reasons = array_keys($signals, true, true);
        return ['product_id' => $code, 'classification' => $reasons ? 'needed' : ($unknown ? 'insufficient_data' : 'not_needed'),
            'evidence' => ['signals' => $signals, 'reasons' => $reasons, 'unknown' => $unknown, 'limitations' => $issues,
                'unit' => $unit, 'availability' => $stock, 'parameters' => $parameters ? get_object_vars($parameters) : null,
                'projection_basis' => $required !== null ? 'balance_required' : ($signals['projected_purchase'] === true ? 'projected_deficit' : null),
                'required_base_units' => $required, 'suggested_base_units' => $plan['packages']['base_units'] ?? null,
                'suggested_packages' => $plan['packages']['packages'] ?? null, 'plan' => $plan]];
    }
}
