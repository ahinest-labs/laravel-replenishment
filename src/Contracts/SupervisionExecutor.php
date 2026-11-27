<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Contracts;

/** Contrato de análisis de sólo lectura para un detector registrado explícitamente. */
interface SupervisionExecutor
{
    /**
     * Evalúa la fotografía de una única ocurrencia.
     * @param array $configuration Configuración histórica.
     * @param int $plannedAt Instante UTC previsto.
     * @return array Estructura con counts y results.
     * @throws \Throwable Cuando el análisis no puede completarse.
     */
    public function execute(array $configuration, int $plannedAt): array;
}
