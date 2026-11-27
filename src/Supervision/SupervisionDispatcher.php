<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Jobs\RunSupervision;
use Asisnet\Replenishment\Models\{SupervisionRun,SupervisionSchedule};
use Asisnet\Replenishment\Services\PersistenceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

/** Reserva ocurrencias en la base propia antes de entregarlas a un transporte asíncrono. */
final class SupervisionDispatcher
{
    /**
     * @param PersistenceConnection $own Destino transaccional.
     * @param ScheduleManager $manager Configuración versionada.
     * @param ExecutorRegistry $registry Detectores disponibles en este proceso.
     */
    public function __construct(private PersistenceConnection $own, private ScheduleManager $manager, private ExecutorRegistry $registry)
    {
    }

    /**
     * Recupera entregas vencidas y reserva una sola ocurrencia atrasada por programación.
     * @return void
     * @throws \Throwable Si falla la persistencia, para que Artisan informe el fallo.
     */
    public function tick(): void
    {
        if ($this->own->connection()->transactionLevel() !== 0) {
            throw new LogicException('Ejecute el Scheduler fuera de una transacción.');
        }
        $now = CarbonImmutable::now()->timestamp;
        SupervisionRun::whereIn('status', ['queued','running'])->where('lease_until', '<=', $now)->chunkById(50, function ($runs) use ($now) {
            foreach ($runs as $run) {
                $this->recover($run->id, $now);
            }
        });
        SupervisionSchedule::where('status', 'active')->where('next_due', '<=', $now)
            ->where(function ($q) { $q->where('missing_recorded', false)->orWhereIn('event_type', $this->registry->types()); })
            ->chunkById(50, function ($schedules) use ($now) {
                foreach ($schedules as $schedule) {
                    $this->reserve($schedule->id, $now, null, null, null);
                }
            });
    }

    /**
     * Reserva una solicitud manual idempotente, incluso si está pausada.
     * @param int $id Programación.
     * @param int $version Versión confirmada.
     * @param string $actor Usuario real.
     * @param string $requestId UUID de la acción. @param bool $sendMail Decisión de la primera solicitud.
     * @return SupervisionRun Ejecución nueva o preexistente.
     * @throws LogicException Ante reserva activa o edición concurrente.
     */
    public function manual(int $id, int $version, string $actor, string $requestId, bool $sendMail = false): SupervisionRun
    {
        if (!Str::isUuid($requestId) || trim($actor) === '' || mb_strlen($actor) > 100) {
            throw new \InvalidArgumentException('La ejecución manual requiere usuario y UUID.');
        }
        return $this->reserve($id, CarbonImmutable::now()->timestamp, $actor, strtolower($requestId), $version, $sendMail);
    }

    /**
     * Serializa solicitudes por cabecera; el envío ocurre después del commit.
     * @param int $id Programación.
     * @param int $now Instante UTC.
     * @param string|null $actor Operador manual.
     * @param string|null $uuid Clave manual.
     * @param int|null $version Versión manual esperada. @param bool $sendMail Envío manual autorizado.
     * @return SupervisionRun|null Resultado o null si otro proceso ya atendió el vencimiento.
     */
    private function reserve(int $id, int $now, ?string $actor, ?string $uuid, ?int $version, bool $sendMail = false): ?SupervisionRun
    {
        if ($this->own->connection()->transactionLevel() !== 0) {
            throw new LogicException('La reserva debe confirmarse antes de despachar.');
        }
        $dispatch = false;
        $run = $this->own->transaction(function () use ($id, $now, $actor, $uuid, $version, $sendMail, &$dispatch) {
            $schedule = SupervisionSchedule::lockForUpdate()->findOrFail($id);
            $scheduled = $actor === null;
            $due = $scheduled ? $schedule->next_due : $now;
            $key = $scheduled ? 's:'.$due : 'm:'.$uuid;
            $previous = SupervisionRun::where('schedule_id', $id)->where('occurrence', $key)->first();
            if (!$scheduled && $previous) {
                if ($previous->requested_by !== $actor || $previous->version !== $version) {
                    throw new LogicException('La solicitud pertenece a otra ejecución.');
                }
                return $previous;
            }
            $available = $this->registry->get($schedule->event_type) !== null;
            if ($scheduled && ($schedule->status !== 'active' || $due === null || $due > $now || (!$available && $schedule->missing_recorded))) {
                return null;
            }
            if (!$scheduled && ($schedule->status === 'archived' || $schedule->version !== $version)) {
                throw new LogicException('La programación cambió. Recargue el detalle.');
            }
            if (SupervisionRun::where('schedule_id', $id)->whereIn('status', ['queued','running'])->exists()) {
                if ($scheduled) {
                    return null;
                }
                throw new LogicException('La programación ya tiene una ejecución reservada.');
            }
            if ($scheduled) {
                $config = $this->manager->configuration($schedule);
                $today = CarbonImmutable::createFromTimestampUTC($now)->setTimezone($config['timezone'])->toDateString();
                $schedule->next_due = ScheduleCalendar::next($config, $now + 1);
                $schedule->missing_recorded = !$available;
                $schedule->save();
                if ($previous || ($config['ends_on'] !== null && $today > $config['ends_on'])) {
                    return null;
                }
            }
            $run = new SupervisionRun(['schedule_id' => $id,'version' => $schedule->version,'occurrence' => $key,
                'mail_requested' => $scheduled || $sendMail, 'origin' => $scheduled ? 'scheduled' : 'manual','planned_at' => $due,'requested_by' => $actor,'attempts' => 0,'deliveries' => 0]);
            if ($available) {
                $this->lease($run, $now);
                $dispatch = true;
            } else {
                $run->fill(['status' => 'not_implemented','finished_at' => $now,'error' => 'El evento todavía no tiene detector.'])->save();
            }
            return $run;
        });
        if ($dispatch) {
            $this->push($run);
        }
        return $run;
    }

    /**
     * Prepara un token nuevo antes de publicar un mensaje.
     * @param SupervisionRun $run Reserva bloqueada.
     * @param int $now Instante UTC.
     * @return void
     */
    private function lease(SupervisionRun $run, int $now): void
    {
        $run->fill(['status' => 'queued','deliveries' => $run->deliveries + 1,'token' => (string)Str::uuid(),'lease_until' => $now + 900])->save();
    }

    /**
     * Despacha sólo mediante una conexión asíncrona admitida. Conserva la reserva si se pierde la confirmación.
     * @param SupervisionRun $run Reserva confirmada.
     * @return void
     */
    public function push(SupervisionRun $run): void
    {
        try {
            $name = config('replenishment.supervision_queue_connection') ?: config('queue.default');
            if (!in_array(config("queue.connections.$name.driver"), ['database','redis','sqs','beanstalkd'], true)) {
                throw new LogicException('Configure una conexión de cola asíncrona para la supervisión.');
            }
            app('queue')->connection($name)->pushOn('replenishment', new RunSupervision($run->id, $run->token));
        } catch (\Throwable $error) {
            $this->own->transaction(function () use ($run, $error) {
                $current = SupervisionRun::lockForUpdate()->findOrFail($run->id);
                if ($current->status === 'queued' && $current->token === $run->token) {
                    $cause = $error instanceof \Illuminate\Database\QueryException ? 'Error de base en el transporte (SQLSTATE '.$error->getCode().').' : $error->getMessage();
                    $current->recordError('dispatch', 'Error al despachar: '.$cause);
                    $current->save();
                    $run->error = $current->error;
                }
            });
        }
    }

    /**
     * Rota entregas perdidas hasta tres veces. Una ejecución iniciada e interrumpida queda fallida.
     * @param int $id Ejecución.
     * @param int $now Instante UTC.
     * @return void
     */
    private function recover(int $id, int $now): void
    {
        $retry = $this->own->transaction(function () use ($id, $now) {
            $run = SupervisionRun::lockForUpdate()->findOrFail($id);
            if (!in_array($run->status, ['queued','running'], true) || $run->lease_until > $now) {
                return null;
            }
            $progress = $run->checkpoint;
            $resumable = $progress !== null;
            $used = $run->deliveries - ($progress['delivery_base'] ?? 0);
            if (($run->status === 'queued' || $resumable) && $used < 3) {
                if ($run->status === 'running') {
                    $run->recordError('recovery', 'Bloque interrumpido. Se reanuda desde el último producto confirmado.');
                }
                $this->lease($run, $now);
                return $run;
            }
            $reason = $run->status === 'running' ? 'El trabajador se interrumpió antes de confirmar el resultado.' :
                ($run->error ?: 'Se agotaron las entregas sin confirmación del trabajador.');
            $run->recordError('recovery', $reason);
            $run->fill(['status' => 'failed','finished_at' => $now,'lease_until' => null,'token' => null])->save();
            return null;
        });
        if ($retry) {
            $this->push($retry);
        }
    }
}
