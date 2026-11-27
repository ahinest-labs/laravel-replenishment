<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Jobs;

use Asisnet\Replenishment\Supervision\SupervisionWorker;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Mensaje sin datos comerciales; el trabajador carga la versión desde la persistencia propia. */
final class RunSupervision implements ShouldQueue
{
    public int $tries = 1;
    public int $timeout = 60;

    /**
     * @param int $runId Ejecución reservada.
     * @param string $token Identificador de esta entrega.
     */
    public function __construct(public int $runId, public string $token)
    {
    }

    /**
     * Delega al servicio idempotente.
     * @param SupervisionWorker $worker Ejecutor técnico.
     * @return void
     */
    public function handle(SupervisionWorker $worker): void
    {
        $worker->handle($this->runId, $this->token);
    }
    /**
     * Conserva la causa de un fallo comunicado por Laravel para esta entrega.
     * @param \Throwable $error Fallo del worker o de su infraestructura.
     * @return void
     */
    public function failed(\Throwable $error): void
    {
        app(SupervisionWorker::class)->failed($this->runId, $this->token, $error);
    }
}
