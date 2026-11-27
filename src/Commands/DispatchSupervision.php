<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Commands;

use Asisnet\Replenishment\Supervision\SupervisionDispatcher;
use Illuminate\Console\Command;

/** Revisa vencimientos y reservas una vez por invocación del Scheduler. */
final class DispatchSupervision extends Command
{
    protected $signature = 'replenishment:supervise';
    protected $description = 'Despacha supervisiones vencidas y recupera entregas interrumpidas';

    /**
     * @param SupervisionDispatcher $dispatcher Servicio de reservas.
     * @return int Código de salida.
     */
    public function handle(SupervisionDispatcher $dispatcher): int
    {
        $dispatcher->tick();
        app(\Asisnet\Replenishment\Supervision\SupervisionMail::class)->dispatchDue();
        return self::SUCCESS;
    }
}
