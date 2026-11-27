<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Contracts;

/** Lee identidades del catálogo y procedencia documental de proveedores sin depender del motor del consumidor. */
interface ProductSupplierEvidenceSource
{
    /** Fija todos los códigos presentes, o comprueba una selección exacta sin perder ceros iniciales.
     * @param string[]|null $selected Identidades específicas; null solicita el catálogo completo.
     * @return iterable<array<string>> Páginas de hasta doscientas identidades únicas de una lectura estable.
     * @throws \Throwable Ante una lectura incompleta. */
    public function codePages(?array $selected): iterable;

    /** Observa maestro, parejas verificadas y diagnósticos, incluso para productos retirados del catálogo.
     * @param string[] $codes Hasta diez códigos congelados. @param string $from Primer día civil incluido.
     * @param string $until Primer día civil excluido del historial. El maestro se consulta con independencia del período.
     * @return array Observación por código con product_name, master_supplier, suppliers y diagnostics.
     * Cada proveedor contiene id, name, from_master y documents. Las fechas documentales son civiles.
     * @throws \Throwable Si falla una fuente indispensable; nunca devuelve un lote parcial. */
    public function evidence(array $codes, string $from, string $until): array;
}
