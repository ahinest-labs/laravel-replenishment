<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Contracts;

use Asisnet\Replenishment\Models\SupervisionNotice;
use Closure;

/** Prepara un informe confirmado y separa los fallos locales del intento de transmisión. */
interface SupervisionMailTransport
{
    /** @param SupervisionNotice $notice Destinatario y versión congelados.
     * @return Closure Acción sin argumentos; devuelve verdadero al confirmar aceptación y falso ante un rechazo explícito; lanza si el desenlace es desconocido.
     * @throws \Throwable Si falla la preparación previa al envío. */
    public function prepare(SupervisionNotice $notice): Closure;
}
