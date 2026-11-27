<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Models\{Policy,ProductSupplier};
use Asisnet\Replenishment\Services\{AdapterRegistry,CommercialConfiguration};
use Brick\Math\BigDecimal;
use InvalidArgumentException;

/** Resuelve el alcance comercial del Evento 1 mediante la misma revisión comprable que la generación manual. */
final class CommercialScope
{
    /** @param CommercialConfiguration $commercial Directorio de proveedores canónicos.
     * @param AdapterRegistry $sources Lectura de la unidad base para seguridad positiva. */
    public function __construct(private CommercialConfiguration $commercial, private AdapterRegistry $sources) {}

    /** Comprueba proveedor y política para el alta, la edición o el inicio.
     * @param array $config Versión comercial. @return array Código canónico y política activa.
     * @throws InvalidArgumentException Si falta vinculación activa, maestro o política. */
    public function resolve(array $config): array
    {
        $policy = Policy::query()->useWritePdo()->where('active', true)->find($config['policy_id'] ?? null);
        if (!$policy) {
            throw new InvalidArgumentException('Seleccione una política activa de reposición.');
        }
        if (count($config['suppliers'] ?? []) !== 1) {
            throw new InvalidArgumentException('Seleccione un único proveedor vinculado.');
        }
        $supplier = $this->commercial->supplier($config['suppliers'][0])->id;
        if (!ProductSupplier::where('supplier_id', $supplier)->where('active', true)->exists()) {
            throw new InvalidArgumentException('El proveedor no tiene vínculos activos.');
        }
        return [$supplier, $policy];
    }

    /** Enumera identidades textuales con una presentación comprable verificada.
     * @param string $supplier Proveedor canónico. @param array|null $products Subconjunto específico o todos.
     * @return string[] Códigos exactos ordenados para el cursor durable. */
    public function eligible(string $supplier, ?array $products = null): array
    {
        $codes = [];
        foreach ($products === null ? [null] : array_chunk($products, 200) as $subset) {
            $query = ProductSupplier::purchaseCandidates()->where('supplier_id', $supplier);
            if ($subset !== null) {
                $query->whereIn('product_id', $subset);
            }
            foreach ($query->lazyById(100) as $relation) {
                if ($relation->purchasePresentationId() !== null) {
                    $codes[] = $relation->product_id;
                }
            }
        }
        sort($codes, SORT_STRING);
        return $codes;
    }

    /** Revalida la selección y la unidad de una hipótesis positiva al guardar.
     * @param array $config Datos de la programación. @return string Código canónico.
     * @throws InvalidArgumentException Si alguna identidad o unidad dejó de ser válida. */
    public function validate(array $config): string
    {
        [$supplier] = $this->resolve($config);
        if ($config['scope'] === 'selected') {
            $missing = array_diff($config['products'], $this->eligible($supplier, $config['products']));
            if ($missing) {
                throw new InvalidArgumentException('El producto '.reset($missing).' no es elegible para este proveedor.');
            }
        }
        $options = $config['planning_options'] ?? [];
        if (isset($options['safety_units']) && BigDecimal::of($options['safety_units'])->isPositive()) {
            if (count($config['products']) !== 1 || ($options['safety_unit'] ?? '') === ''
                || $this->sources->resolve('products')->find($config['products'][0])?->stockUnit !== $options['safety_unit']) {
                throw new InvalidArgumentException('La seguridad positiva requiere un solo producto y su unidad base verificada.');
            }
        }
        return $supplier;
    }
}
