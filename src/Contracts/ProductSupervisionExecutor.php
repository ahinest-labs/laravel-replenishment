<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Contracts;

/** Análisis reanudable de lectura. El trabajador confirma cada resultado junto con su cursor. */
interface ProductSupervisionExecutor
{
    /** Fija el ámbito del detector y los límites estables del recorrido.
     * @param array $configuration Versión de la programación. @return array Contexto estable.
     * @throws \InvalidArgumentException Si la configuración requerida por el detector es inválida. */
    public function prepare(array $configuration): array;

    /** Analiza como máximo un producto posterior al cursor.
     * @param array $configuration Versión de la programación. @param array $checkpoint Contexto y último código confirmado.
     * @param string $actor Referencia del solicitante o del proceso programado.
     * @param \Carbon\CarbonImmutable $day Día operativo fijado al inicio en la zona del planificador.
     * @param callable $confirmStatistics Vincula la preparación de ese producto al intento vigente.
     * @return array|null Identidad, clasificación y evidencia; continuation opcional se confirma junto con el cursor. Null indica fin.
     * @throws \Throwable Si el origen no pudo completar la lectura. */
    public function next(array $configuration, array $checkpoint, string $actor, \Carbon\CarbonImmutable $day, callable $confirmStatistics): ?array;
}
