<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Contracts\ProductSupervisionExecutor;
use Asisnet\Replenishment\Models\{ProductSupplier, SupplierPresentation};
use Carbon\CarbonImmutable;

/** Examina la configuración propia por producto y conserva la evidencia de cada proveedor supervisado. */
final class MissingPresentation implements ProductSupervisionExecutor
{
    /** @param ProductExclusions $exclusions Evaluación previa de las reglas de la versión. */
    public function __construct(private ProductExclusions $exclusions) {}

    /** Fija el límite de los vínculos al inicio para que las altas posteriores esperen a otra ejecución.
     * @param array $configuration Versión que contiene proveedores y selección opcionales.
     * @return array Límite de identidad y cursor inicial. */
    public function prepare(array $configuration): array
    {
        $upper = ProductSupplier::activeForSuppliers($configuration['suppliers'])->max('id');
        return ['upper_id' => (int)$upper, 'after' => null];
    }

    /** Evalúa un producto tras el cursor confirmado y lee las últimas revisiones en bloque.
     * @param array $configuration Ámbito congelado. @param array $checkpoint Límite de vínculos y último producto.
     * @param string $actor Solicitante registrado por el trabajador. @param CarbonImmutable $day Día operativo.
     * @param callable $confirmStatistics Reservado para detectores con preparación de ventas.
     * @return array|null Observación individual con todos sus vínculos, o fin del ámbito. */
    public function next(array $configuration, array $checkpoint, string $actor, CarbonImmutable $day, callable $confirmStatistics): ?array
    {
        $links = ProductSupplier::activeForSuppliers($configuration['suppliers'])->where('id', '<=', $checkpoint['upper_id']);
        $products = (clone $links)->select('product_id')->distinct();
        if ($checkpoint['after'] !== null) {
            $products->where('product_id', '>', $checkpoint['after']);
        }
        $selected = null;
        if ($configuration['scope'] === 'selected') {
            $codes = $configuration['products'];
            if (count($codes) <= 500) {
                $products->whereIn('product_id', $codes);
            } else {
                // Respeta el límite de parámetros SQL sin cambiar el orden del cursor de la base.
                $selected = array_fill_keys($codes, true);
            }
        }
        $size = empty($configuration['exclusions']) ? 1 : ProductExclusions::PAGE_SIZE;
        $candidates = $products->lazyById($selected === null ? $size : 100, 'product_id')->pluck('product_id');
        if ($selected !== null) {
            $candidates = $candidates->filter(fn ($code) => isset($selected[$code]));
        }
        foreach ($candidates->chunk($size) as $chunk) {
            $page = $chunk->values()->all();
            foreach ($page as $i => $code) {
                $item = $this->exclusions->screen($configuration, $checkpoint, $code, array_slice($page, $i),
                    fn () => $this->observe($links, $code, $day));
                if ($item !== null) {
                    return $item;
                }
            }
        }
        return null;
    }

    /** Examina todos los vínculos vigentes del candidato autorizado.
     * @param \Illuminate\Database\Eloquent\Builder $links Ámbito de vínculos. @param string $code Identidad.
     * @param CarbonImmutable $day Día operativo. @return array|null Observación o ausencia de vínculos. */
    private function observe(\Illuminate\Database\Eloquent\Builder $links, string $code, CarbonImmutable $day): ?array
    {
        $relations = (clone $links)->where('product_id', $code)->orderBy('supplier_id')->orderBy('id')
            ->with(['presentations' => function ($rows) {
                $table = $rows->getRelated()->getTable();
                $current = SupplierPresentation::query()->currentCommercial()->select('id');
                $rows->latestCommercialRevision()->leftJoinSub($current, 'current_revision', $table.'.id', '=', 'current_revision.id')
                    ->select($table.'.*', 'current_revision.id as current_id')->with('purchaseUnit')
                    ->orderBy($table.'.purchase_unit_id')->orderBy($table.'.id');
            }])->get();
        if ($relations->isEmpty()) {
            return null;
        }
        $rows = $relations->map(fn ($relation) => $this->inspect($relation))->all();
        $affected = count(array_filter($rows, fn ($row) => $row['purchase_presentation_id'] === null));
        return ['product_id' => $code, 'classification' => $affected ? 'missing_presentation' : 'configured',
            'evidence' => ['operating_day' => $day->toDateString(), 'affected_links' => $affected, 'links' => $rows]];
    }

    /** Describe una vinculación con los valores observados, incluidas revisiones inactivas o ilegibles.
     * @param ProductSupplier $relation Vínculo y relaciones precargadas. @return array Diagnóstico por proveedor. */
    private function inspect(ProductSupplier $relation): array
    {
        // La misma lectura de revisiones trae la pertenencia al ámbito currentCommercial.
        $current = $relation->presentations->whereNotNull('current_id');
        $relation->setRelation('currentPresentations', $current);
        $id = $relation->purchasePresentationId();
        $reasons = [];
        if ($relation->presentations->isEmpty()) {
            $reasons[] = 'no_presentation';
        } elseif ($current->count() > 1) {
            $reasons[] = 'ambiguous_presentations';
        }
        $revisions = [];
        foreach ($relation->presentations as $presentation) {
            $issues = $presentation->id === $id ? [] : $presentation->purchaseIssues();
            if ($id === null) {
                $reasons = array_merge($reasons, $issues);
            }
            $revisions[] = [
                'id' => $presentation->id, 'revision' => $presentation->revision, 'active' => $presentation->active,
                'current_commercial' => $presentation->current_id !== null,
                'unit_id' => $presentation->purchase_unit_id, 'unit_code' => $presentation->purchaseUnit?->code,
                'unit_name' => $presentation->purchaseUnit?->name, 'unit_active' => $presentation->purchaseUnit?->active,
                'factor' => $presentation->getRawOriginal('base_units_per_package'),
                'minimum' => $presentation->getRawOriginal('minimum_packages'), 'multiple' => $presentation->getRawOriginal('package_multiple'),
                'issues' => $issues,
            ];
        }
        if ($id === null && !$reasons) {
            throw new \RuntimeException('La vigencia comercial cambió durante la lectura. Se requiere una nueva observación.');
        }
        return ['relation_id' => $relation->id, 'supplier_id' => $relation->supplier_id, 'purchase_presentation_id' => $id,
            'reasons' => array_values(array_unique($reasons)), 'presentations' => $revisions];
    }
}
