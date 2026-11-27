<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Contracts\{ProductSupervisionExecutor, SupervisionExecutor};

/** Catálogo explícito de ejecutores; sólo se anuncian los eventos registrados por la instalación. */
final class ExecutorRegistry
{
    private array $executors = [];

    /**
     * Asocia una implementación a un evento.
     * @param string $type Tipo conocido.
     * @param SupervisionExecutor|ProductSupervisionExecutor $executor Analizador de sólo lectura.
     * @return void
     * @throws \InvalidArgumentException Ante tipo desconocido.
     */
    public function register(string $type, SupervisionExecutor|ProductSupervisionExecutor $executor): void
    {
        if (!in_array($type, ScheduleManager::TYPES, true)) {
            throw new \InvalidArgumentException('Tipo de supervisión desconocido.');
        }
        $this->executors[$type] = $executor;
    }

    /**
     * @param string $type Evento.
     * @return SupervisionExecutor|ProductSupervisionExecutor|null Implementación disponible.
     */
    public function get(string $type): SupervisionExecutor|ProductSupervisionExecutor|null
    {
        return $this->executors[$type] ?? null;
    }

    /**
     * Enumera los eventos operativos.
     * @return string[] Tipos con ejecutor.
     */
    public function types(): array
    {
        return array_keys($this->executors);
    }
}
