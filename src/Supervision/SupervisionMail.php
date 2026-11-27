<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Contracts\SupervisionMailTransport;
use Asisnet\Replenishment\Jobs\SendSupervisionNotice;
use Asisnet\Replenishment\Models\{SupervisionNotice,SupervisionRun};
use Asisnet\Replenishment\Services\PersistenceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Publica una bandeja de salida durable y protege cada intento de entrega mediante un token. */
final class SupervisionMail
{
    /** @param PersistenceConnection $own Conexión dedicada del paquete. */
    public function __construct(private PersistenceConnection $own) {}

    /** Registra los destinatarios dentro de la misma transacción que finaliza la ejecución.
     * @param SupervisionRun $run Ejecución bloqueada. @param array $config Fotografía de esa versión. @return void */
    public function record(SupervisionRun $run, array $config): void
    {
        if (!$run->mail_requested || $run->status !== 'completed') {
            return;
        }
        foreach ($config['recipients'] as $recipient) {
            SupervisionNotice::firstOrCreate(['run_id'=>$run->id,'recipient'=>$recipient], [
                'version'=>$run->version,'status'=>'pending','attempts'=>0,'requested_at'=>$run->finished_at,'available_at'=>$run->finished_at,
            ]);
        }
    }

    /** Despacha un lote acotado y recupera reservas vencidas sin repetir una transmisión iniciada.
     * @return void @throws \Throwable Ante un fallo del almacenamiento propio. */
    public function dispatchDue(): void
    {
        $now = CarbonImmutable::now()->timestamp;
        $ids = SupervisionNotice::whereIn('status',['pending','sending'])->where('available_at','<=',$now)
            ->orderBy('available_at')->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            $token = $this->own->transaction(function () use ($id,$now) {
                $row = SupervisionNotice::lockForUpdate()->findOrFail($id);
                if (!in_array($row->status,['pending','sending'],true) || $row->available_at > $now) {
                    return null;
                }
                if ($row->transport_at !== null) {
                    $row->fill(['status'=>'uncertain','token'=>null,'last_error'=>'El transporte se inició sin confirmación registrada.'])->save();
                    return null;
                }
                if ($row->attempts >= 3) {
                    $row->fill(['status'=>'failed','token'=>null,'last_error'=>'Se agotaron los intentos previos al envío.'])->save();
                    return null;
                }
                $token = (string)Str::uuid();
                $row->fill(['status'=>'pending','attempts'=>$row->attempts + 1,'token'=>$token,'available_at'=>$now + 900])->save();
                return $token;
            });
            if ($token === null) {
                continue;
            }
            try {
                $name = config('replenishment.supervision_queue_connection') ?: config('queue.default');
                if (!in_array(config("queue.connections.$name.driver"), ['database','redis','sqs','beanstalkd'], true)) {
                    throw new \LogicException('Se requiere una cola asíncrona.');
                }
                app('queue')->connection($name)->pushOn('replenishment-mail',new SendSupervisionNotice($id,$token));
            } catch (\Throwable) {
                $this->preflightFailure($id,$token,'pending','No se confirmó el despacho a la cola de correo.');
            }
        }
    }

    /** Prepara el HTML sin bloqueos y cerca el comienzo del transporte antes de transmitir.
     * @param int $id Notificación individual. @param string $token Reserva del despacho. @return void */
    public function deliver(int $id, string $token): void
    {
        if ($this->own->connection()->transactionLevel() !== 0) {
            throw new \LogicException('Ejecute el correo fuera de una transacción propia.');
        }
        $notice = $this->own->transaction(function () use ($id,$token) {
            $row = SupervisionNotice::lockForUpdate()->findOrFail($id);
            if ($row->status !== 'pending' || $row->token !== $token || $row->available_at <= CarbonImmutable::now()->timestamp) {
                return null;
            }
            $row->fill(['status'=>'sending','available_at'=>CarbonImmutable::now()->timestamp + 300])->save();
            return $row;
        });
        if (!$notice) {
            return;
        }
        try {
            $class = config('replenishment.supervision_mail_transport');
            if (!is_string($class) || !is_a($class,SupervisionMailTransport::class,true)) {
                throw new \LogicException('Falta el transporte del consumidor.');
            }
            $send = app($class)->prepare($notice);
        } catch (\Throwable) {
            $this->preflightFailure($id,$token,'sending','No se pudo preparar el informe o el transporte.');
            return;
        }
        $ready = $this->own->transaction(function () use ($id,$token) {
            $row = SupervisionNotice::lockForUpdate()->findOrFail($id);
            $now = CarbonImmutable::now()->timestamp;
            if ($row->status !== 'sending' || $row->token !== $token || $row->transport_at !== null || $row->available_at <= $now) {
                return false;
            }
            $row->fill(['transport_at'=>$now,'available_at'=>$now + 300])->save();
            return true;
        });
        if (!$ready) {
            return;
        }
        try {
            $accepted = $send();
        } catch (\Throwable) {
            $accepted = null;
        }
        $this->own->transaction(function () use ($id,$token,$accepted) {
            $row = SupervisionNotice::lockForUpdate()->findOrFail($id);
            if ($row->status === 'sending' && $row->token === $token) {
                [$status,$error] = match ($accepted) {
                    true => ['sent',null],
                    false => ['failed','El transporte declinó el mensaje sin aceptarlo.'],
                    default => ['uncertain','Falta confirmación de aceptación del transporte.'],
                };
                $row->fill(['status'=>$status,'token'=>null,'accepted_at'=>$accepted === true ? CarbonImmutable::now()->timestamp : null,
                    'last_error'=>$error])->save();
            }
        });
    }

    /** Invalida la entrega anterior y limita las repeticiones en etapas previas a SMTP.
     * @param int $id Notificación. @param string $token Reserva. @param string $stage Estado esperado.
     * @param string $message Diagnóstico público sin datos SMTP. @return void */
    private function preflightFailure(int $id, string $token, string $stage, string $message): void
    {
        $this->own->transaction(function () use ($id,$token,$stage,$message) {
            $row = SupervisionNotice::lockForUpdate()->findOrFail($id);
            if ($row->token === $token && $row->status === $stage && $row->transport_at === null) {
                $row->fill(['status'=>$row->attempts >= 3 ? 'failed' : 'pending','token'=>null,
                    'available_at'=>CarbonImmutable::now()->timestamp + 60 * $row->attempts,'last_error'=>$message])->save();
            }
        });
    }
}
