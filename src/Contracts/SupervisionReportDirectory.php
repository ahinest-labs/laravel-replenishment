<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Contracts;

/** Completa rótulos descriptivos para el informe sin intervenir en la clasificación. */
interface SupervisionReportDirectory
{
    /** @param array $items Observaciones con código, clasificación y evidencia.
     * @return array Mapa por código con descripción y nombres de proveedores disponibles. */
    public function labels(array $items): array;
}
