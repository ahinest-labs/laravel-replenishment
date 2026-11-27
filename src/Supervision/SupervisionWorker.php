<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Models\{ScheduleVersion,SupervisionRun};
use Asisnet\Replenishment\Services\PersistenceConnection;
use Asisnet\Replenishment\Contracts\ProductSupervisionExecutor;
use Asisnet\Replenishment\Models\SupervisionProduct;
use Asisnet\Replenishment\Services\GenerationFailure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Reclama la entrega una vez y publica sólo resultados completos de su versión congelada. */
final class SupervisionWorker
{
    /**
     * @param PersistenceConnection $own Conexión propia.
     * @param ExecutorRegistry $registry Ejecutores locales.
     * @param SupervisionDispatcher $dispatcher Transporte de las continuaciones confirmadas.
     */
    public function __construct(private PersistenceConnection $own, private ExecutorRegistry $registry, private SupervisionDispatcher $dispatcher)
    {
    }

    /**
     * Reclama la entrega, libera la transacción para el análisis y confirma sólo una reserva vigente.
     * @param int $id Ejecución durable.
     * @param string $token Reserva emitida por el despachador.
     * @return void
     * @throws \Throwable Ante fallo de infraestructura que impide registrar el desenlace.
     */
    public function handle(int $id, string $token): void
    {
        if ($this->own->connection()->transactionLevel() !== 0) {
            throw new \LogicException('El trabajador de supervisión debe iniciarse fuera de una transacción propia.');
        }
        $reservation = $this->own->transaction(function () use ($id, $token): ?array {
            $run = SupervisionRun::lockForUpdate()->find($id);
            $now = CarbonImmutable::now()->timestamp;
            if (!$run || $run->status !== 'queued' || $run->token !== $token || $run->lease_until <= $now) {
                return null;
            }
            $config = ScheduleVersion::where('schedule_id', $run->schedule_id)->where('version', $run->version)->firstOrFail()->configuration;
            if ($this->registry->get($config['event_type']) instanceof ProductSupervisionExecutor && $run->checkpoint === null) {
                $zone = $config['timezone'];
                $day = CarbonImmutable::createFromTimestamp($run->started_at ?? $now, $zone)->toDateString();
                $run->checkpoint = ['delivery_base' => 0, 'processed' => 0, 'operating_day' => $day, 'timezone' => $zone];
            }
            $run->fill(['status' => 'running','started_at' => $run->started_at ?? $now,'attempts' => $run->attempts + 1,'lease_until' => $now + 180])->save();
            return [$run, $config];
        });
        if (!$reservation) {
            return;
        }
        $start = hrtime(true);
        [$claimed, $config] = $reservation;
        $executor = $this->registry->get($config['event_type']);
        if ($executor instanceof ProductSupervisionExecutor) {
            $this->processProduct($claimed, $config, $executor, $start);
            return;
        }
        $outcome = $this->evaluate($claimed, $config);
        $duration = intdiv(hrtime(true) - $start, 1000000);

        $this->own->transaction(function () use ($id, $token, $outcome, $duration, $config) {
            $run = SupervisionRun::lockForUpdate()->findOrFail($id);
            $now = CarbonImmutable::now()->timestamp;
            if ($run->status !== 'running' || $run->token !== $token || $run->lease_until <= $now) {
                return;
            }
            $run->fill($outcome);
            if ($run->status === 'failed') {
                $run->recordError('executor', $outcome['error']);
            }
            $run->fill(['duration_ms' => $duration,'finished_at' => $now,
                'lease_until' => null,'token' => null])->save();
            app(SupervisionMail::class)->record($run,$config);
        });
    }

    /**
     * Evalúa la versión reservada sin bloqueos y conserva el desenlace en memoria hasta su confirmación.
     * @param SupervisionRun $run Ejecución con inicio confirmado.
     * @param array $config Configuración histórica.
     * @return array Estado, datos o causa de fallo que podrá publicar el titular de la reserva.
     * @throws \Throwable Si no se puede leer la configuración histórica.
     */
    private function evaluate(SupervisionRun $run, array $config): array
    {
        $executor = $this->registry->get($config['event_type']);
        if (!$executor) {
            return ['status' => 'not_implemented', 'error' => 'El evento todavía no tiene detector.'];
        }
        try {
            $data = $executor->execute($config, $run->planned_at);
            if (!is_array($data['counts'] ?? null) || !is_array($data['results'] ?? null)) {
                throw new \UnexpectedValueException('El detector devolvió un resultado incompleto.');
            }
            return ['status' => 'completed', 'counts' => $data['counts'], 'results' => $data['results'], 'error' => null];
        } catch (\Throwable $error) {
            return ['status' => 'failed', 'counts' => null, 'results' => null, 'error' => $error->getMessage() ?: 'Falló el detector.'];
        }
    }

    /**
     * Confirma un único paso de selección o análisis y entrega la continuación después del commit.
     * @param SupervisionRun $claimed Reserva confirmada. @param array $config Programación congelada.
     * @param ProductSupervisionExecutor $executor Detector por producto. @param int $start Reloj monotónico inicial.
     * @return void @throws \Throwable Si falla la persistencia de resultados.
     */
    private function processProduct(SupervisionRun $claimed, array $config, ProductSupervisionExecutor $executor, int $start): void
    {
        $progress = $claimed->checkpoint;
        $preparing = !isset($progress['context']);
        $item = null;
        $failure = null;
        try {
            $day = $this->operatingDay($progress);
            if ($preparing) {
                $progress['context'] = $executor->prepare($config);
            } else {
                $item = $executor->next($config, $progress['context'], $claimed->requested_by ?? 'scheduler', $day,
                    fn (array $data) => $this->confirmStatistics($claimed, $data));
                $directory = config('replenishment.supervision_report_directory');
                if ($item !== null && $item['classification'] !== 'excluded' && is_string($directory)
                    && is_a($directory, \Asisnet\Replenishment\Contracts\SupervisionReportDirectory::class, true)) {
                    $item['evidence']['report_labels'] = app($directory)->labels([$item])[$item['product_id']];
                }
            }
        } catch (\InvalidArgumentException $error) {
            $failure = $error->getMessage();
        } catch (\Throwable $error) {
            try {
                $this->operatingDay($progress);
                $this->failed($claimed->id, $claimed->token, GenerationFailure::describe($error));
                return;
            } catch (\InvalidArgumentException $changed) {
                $failure = $changed->getMessage();
            }
        }
        $next = $this->own->transaction(function () use ($claimed, $config, $progress, $preparing, $item, $failure, $start) {
            $run = SupervisionRun::lockForUpdate()->findOrFail($claimed->id);
            $now = CarbonImmutable::now()->timestamp;
            if ($run->status !== 'running' || $run->token !== $claimed->token || $run->lease_until <= $now) {
                return null;
            }
            try {
                $this->operatingDay($progress);
            } catch (\InvalidArgumentException $changed) {
                $failure = $changed->getMessage();
            }
            $run->duration_ms = ($run->duration_ms ?? 0) + intdiv(hrtime(true) - $start, 1000000);
            if ($failure !== null) {
                $run->recordError('executor', $failure);
                $run->fill(['status' => 'failed', 'finished_at' => $now, 'token' => null, 'lease_until' => null])->save();
                return null;
            }
            if (!$preparing && $item === null) {
                $counts = SupervisionProduct::where('run_id', $run->id)->groupBy('classification')
                    ->selectRaw('classification, COUNT(*) AS total')->pluck('total', 'classification');
                $totals = [];
                $categories = match ($config['event_type']) {
                    'missing_presentation' => ['missing_presentation', 'configured'],
                    'missing_supplier_link' => ['missing_supplier_link', 'linked', 'insufficient_data'],
                    default => ['needed','not_needed','insufficient_data'],
                };
                foreach ($categories as $key) {
                    $totals[$key] = (int)($counts[$key] ?? 0);
                }
                if (isset($counts['excluded'])) {
                    $totals['excluded'] = (int)$counts['excluded'];
                }
                $run->fill(['status' => 'completed', 'finished_at' => $now, 'token' => null, 'lease_until' => null,
                    'counts' => $totals, 'results' => ['products' => array_sum($totals)], 'error' => null])->save();
                app(SupervisionMail::class)->record($run,$config);
                return null;
            }
            if ($item !== null) {
                if (isset($item['continuation'])) {
                    $progress['context']['continuation'] = $item['continuation'];
                    unset($item['continuation']);
                }
                if (isset($item['evidence']['matched_rules'])) {
                    $item['evidence']['schedule_id'] = $run->schedule_id;
                    $item['evidence']['schedule_version'] = $run->version;
                    $item['evidence']['operating_day'] = $progress['operating_day'];
                }
                SupervisionProduct::create(['run_id' => $run->id] + $item);
                unset($progress['context']['statistics']);
                $progress['context']['after'] = $item['product_id'];
                $progress['processed']++;
            }
            $progress['delivery_base'] = $run->deliveries;
            $run->fill(['checkpoint' => $progress, 'status' => 'queued', 'token' => (string)Str::uuid(),
                'deliveries' => $run->deliveries + 1, 'lease_until' => $now + 900, 'error' => null])->save();
            return $run;
        });
        if ($next !== null) {
            $this->dispatcher->push($next);
        }
    }

    /** Valida el día y la zona del primer inicio incluso al recuperar o confirmar una entrega.
     * @param array $progress Avance durable de la ejecución. @return CarbonImmutable Medianoche civil original.
     * @throws \InvalidArgumentException Si cambió el día o la ejecución anterior al ajuste no lo fijó. */
    private function operatingDay(array $progress): CarbonImmutable
    {
        if (!isset($progress['operating_day'], $progress['timezone'])) {
            throw new \InvalidArgumentException('La ejecución anterior no fijó su día operativo. Inicie una nueva supervisión.');
        }
        $today = CarbonImmutable::now($progress['timezone'])->startOfDay();
        if ($progress['operating_day'] !== $today->toDateString()) {
            throw new \InvalidArgumentException('Cambió el día operativo. Se conservan los productos confirmados del '.$progress['operating_day'].'.');
        }
        return $today;
    }

    /** Vincula la preparación al producto y a la reserva dentro de la transacción que publica ventas.
     * @param SupervisionRun $claimed Entrega que leyó el ERP. @param array $data Producto y procedencia.
     * @return void @throws \RuntimeException Si otra entrega posee el bloque; se revierte la publicación. */
    private function confirmStatistics(SupervisionRun $claimed, array $data): void
    {
        $this->own->transaction(function () use ($claimed, $data) {
            $run = SupervisionRun::lockForUpdate()->findOrFail($claimed->id);
            if ($run->status !== 'running' || $run->token !== $claimed->token || $run->lease_until <= CarbonImmutable::now()->timestamp) {
                throw new \RuntimeException('La reserva venció antes de confirmar la preparación estadística.');
            }
            $progress = $run->checkpoint;
            $this->operatingDay($progress);
            $progress['context']['statistics'] = $data;
            $run->checkpoint = $progress;
            $run->save();
        });
    }

    /**
     * Finaliza exclusivamente la reserva a la que pertenece el fallo; una entrega antigua no altera la vigente.
     * @param int $id Ejecución.
     * @param string $token Reserva.
     * @param \Throwable $error Fallo técnico.
     * @return void
     */
    public function failed(int $id, string $token, \Throwable $error): void
    {
        $this->own->transaction(function () use ($id, $token, $error) {
            $run = SupervisionRun::lockForUpdate()->find($id);
            $now = CarbonImmutable::now()->timestamp;
            if (!$run || $run->token !== $token || $run->lease_until <= $now || !in_array($run->status, ['queued','running'], true)) {
                return;
            }
            $run->recordError('worker', $error->getMessage() ?: 'Fallo técnico del trabajador.');
            if ($run->checkpoint !== null && $run->status === 'running') {
                // La recuperación rotará el token y aplicará su límite por bloque.
                $run->lease_until = $now;
                $run->save();
                return;
            }
            $run->fill(['status' => 'failed','finished_at' => $now,'token' => null,'lease_until' => null])->save();
        });
    }
}
