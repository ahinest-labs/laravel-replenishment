<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Jobs;

use Asisnet\Replenishment\Supervision\SupervisionMail;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Entrega aislada por destinatario; la bandeja durable controla los reintentos. */
final class SendSupervisionNotice implements ShouldQueue
{
    public int $tries = 1;
    public int $timeout = 120;

    /** @param int $noticeId Identificador de auditoría. @param string $token Reserva de la entrega. */
    public function __construct(public int $noticeId, public string $token) {}

    /** @param SupervisionMail $mail Servicio idempotente. @return void */
    public function handle(SupervisionMail $mail): void
    {
        $mail->deliver($this->noticeId,$this->token);
    }
}
