<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Tests;

use Asisnet\Replenishment\Contracts\SupervisionExecutor;
use Asisnet\Replenishment\Jobs\RunSupervision;
use Asisnet\Replenishment\Models\{ScheduleVersion,SupervisionRun,SupervisionSchedule};
use Asisnet\Replenishment\ReplenishmentServiceProvider;
use Asisnet\Replenishment\Services\PackageMigrator;
use Asisnet\Replenishment\Supervision\{ExecutorRegistry,ScheduleCalendar,ScheduleManager,SupervisionDispatcher,SupervisionWorker};
use Asisnet\Replenishment\Contracts\{InventoryParameterSource, InventorySource, ProductSource, PurchaseHistorySource, PurchaseSource, ReservationSource};
use Asisnet\Replenishment\DTO\{InventoryData, InventoryParameterData, ProductData};
use Asisnet\Replenishment\Models\{Policy, ProductSupplier, SupervisionProduct};
use Asisnet\Replenishment\Supervision\ReplenishmentNeeded;
use Asisnet\Replenishment\Contracts\CommercialHistorySource;
use Asisnet\Replenishment\DTO\{CommercialHistoryWindow, InventoryMovementData};
use Asisnet\Replenishment\Models\CommercialSalesRun;
use Asisnet\Replenishment\Services\CommercialSalesStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;

/** Verifica calendario, cola y reserva con persistencia y transporte SQLite independientes. */
final class SupervisionTest extends TestCase
{
    /**
     * @param mixed $app Aplicación aislada.
     * @return array Proveedor de integración.
     */
    protected function getPackageProviders($app): array
    {
        return [ReplenishmentServiceProvider::class];
    }

    /**
     * Configura destinos efímeros sin credenciales externas.
     * @param mixed $app Aplicación.
     * @return void
     */
    protected function defineEnvironment($app): void
    {
        foreach (['own','other','broker'] as $name) {
            $app['config']->set('database.connections.'.$name, ['driver' => 'sqlite','database' => ':memory:','foreign_key_constraints' => true]);
        }
        $app['config']->set('database.default', 'other');
        $app['config']->set('replenishment.connection', 'own');
        $app['config']->set('replenishment.supervision_queue_connection', 'testbroker');
        $app['config']->set('queue.connections.testbroker', ['driver' => 'database','connection' => 'broker','table' => 'jobs','queue' => 'default','retry_after' => 90]);
    }

    /**
     * Inicializa migraciones y la tabla técnica de cola exclusivamente en memoria.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-11-26 11:59:00 UTC');
        app(PackageMigrator::class)->run();
        app('db')->connection('broker')->statement('CREATE TABLE jobs (id INTEGER PRIMARY KEY, queue TEXT, payload TEXT, attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)');
    }

    /**
     * Libera el reloj simulado.
     * @return void
     */
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array Configuración diaria sin detector.
     */
    private function config(): array
    {
        return ['name' => 'Mañana','frequency' => 'daily','time' => '08:00','scope' => 'all','products' => [],
            'event_type' => 'missing_supplier_link','recipients' => ['uno@example.test','dos@example.test']];
    }

    /**
     * @return SupervisionSchedule Programación activa antes de su primer vencimiento.
     */
    private function active(): SupervisionSchedule
    {
        $manager = app(ScheduleManager::class);
        $s = $manager->save($this->config(), 'creador');
        self::assertSame('paused', $s->status);
        return $manager->transition($s->id, 1, 'active', 'gestor');
    }

    /**
     * Registra un ejecutor ficticio que observa únicamente el trabajo del proceso de prueba.
     * @return SupervisionExecutor Analizador con contador de llamadas.
     */
    private function detector(): SupervisionExecutor
    {
        /** Ejecutor de prueba que registra invocaciones y permite provocar un fallo. */
        $executor = new class () implements SupervisionExecutor {
            public int $calls = 0;
            public bool $fail = false;
            public ?\Closure $during = null;
            /**
             * Cuenta invocaciones sin consultar fuentes comerciales.
             * @param array $configuration Versión reservada.
             * @param int $plannedAt Instante.
             * @return array Datos sintéticos.
             * @throws \RuntimeException Si se solicita el fallo.
             */
            public function execute(array $configuration, int $plannedAt): array
            {
                $this->calls++;
                if ($this->during) {
                    ($this->during)();
                }
                if ($this->fail) {
                    throw new \RuntimeException('Fallo de prueba controlado');
                }
                return ['counts' => ['prueba' => 1],'results' => ['nombre' => $configuration['name']]];
            }
        };
        app(ExecutorRegistry::class)->register('missing_supplier_link', $executor);
        return $executor;
    }

    /**
     * Comprueba días inexistentes, límites inclusivos y el cambio de día operativo respecto a UTC.
     * @return void
     */
    public function testCalendar(): void
    {
        $c = $this->config() + ['timezone' => 'America/Caracas','starts_on' => null,'ends_on' => null];
        $next = fn ($config, $from) => ScheduleCalendar::next($config, strtotime($from));
        self::assertSame(strtotime('2026-11-27 02:30 UTC'), $next(array_replace($c, ['time' => '22:30','frequency' => 'weekly','weekday' => 4]), '2026-11-27 00:05 UTC'));
        self::assertSame(strtotime('2026-05-31 12:00 UTC'), $next(array_replace($c, ['frequency' => 'monthly','monthday' => 31]), '2026-04-01 UTC'));
        self::assertSame(strtotime('2026-03-09 06:30 UTC'), $next(array_replace($c, ['time' => '02:30','timezone' => 'America/New_York']), '2026-03-08 05:00 UTC'));
        self::assertSame(strtotime('2026-11-28 12:00 UTC'), $next(array_replace($c, ['starts_on' => '2026-11-28','ends_on' => '2026-11-28']), '2026-11-26 UTC'));
        self::assertNull($next(array_replace($c, ['ends_on' => '2026-11-26']), '2026-11-26 12:00:01 UTC'));
    }

    /**
     * Conserva revisiones, ubicación de tablas y un solo diagnóstico programado sin generar mensajes.
     * @return void
     */
    public function testMissingExecutorIsolationAndArchive(): void
    {
        $s = $this->active();
        $manager = app(ScheduleManager::class);
        $dispatcher = app(SupervisionDispatcher::class);
        $uuid = (string)Str::uuid();
        $manual = $dispatcher->manual($s->id, 2, 'operador', $uuid);
        self::assertSame($manual->id, $dispatcher->manual($s->id, 2, 'operador', $uuid)->id);
        self::assertSame('not_implemented', $manual->status);
        self::assertSame($s->next_due, $s->fresh()->next_due);
        self::assertNull($manual->counts);
        self::assertNull($manual->results);
        CarbonImmutable::setTestNow('2026-11-26 12:00 UTC');
        $this->artisan('replenishment:supervise')->assertExitCode(0);
        CarbonImmutable::setTestNow('2026-11-28 12:00 UTC');
        $dispatcher->tick();
        self::assertSame(2, SupervisionRun::count());
        self::assertSame(0, app('db')->connection('broker')->table('jobs')->count());
        $manager->transition($s->id, 2, 'paused', 'gestor');
        $manager->transition($s->id, 3, 'archived', 'gestor');
        self::assertSame(4, ScheduleVersion::count());
        self::assertSame([], ScheduleVersion::firstOrFail()->configuration['products']);
        self::assertSame(2, $manual->fresh()->version);
        self::assertFalse(app('db')->connection('other')->getSchemaBuilder()->hasTable('replenishment_supervision_runs'));
        app(PackageMigrator::class)->run(true);
        self::assertFalse(app('db')->connection('own')->getSchemaBuilder()->hasTable('replenishment_schedules'));
    }

    /**
     * Consume mensajes de la cola real de prueba y rechaza duplicados durante y después de la reserva.
     * @return void
     */
    public function testManualScheduledAndDuplicateDelivery(): void
    {
        $executor = $this->detector();
        $s = $this->active();
        $dispatch = app(SupervisionDispatcher::class);
        $uuid = (string)Str::uuid();
        $run = $dispatch->manual($s->id, 2, 'operador', $uuid);
        self::assertSame($run->id, $dispatch->manual($s->id, 2, 'operador', $uuid)->id);
        try {
            $dispatch->manual($s->id, 2, 'otro', (string)Str::uuid());
            self::fail('Debía respetarse la reserva.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('reservada', $error->getMessage());
        }
        CarbonImmutable::setTestNow('2026-11-26 12:00 UTC');
        $dispatch->tick();
        self::assertSame(0, $executor->calls);
        self::assertSame(1, SupervisionRun::count());
        $queue = app('queue')->connection('testbroker');
        self::assertNull($queue->pop('default'));
        $queue->pop('replenishment')->fire();
        (new RunSupervision($run->id, $run->token))->handle(app(SupervisionWorker::class));
        self::assertSame(1, $executor->calls);
        self::assertSame('completed', $run->fresh()->status);
        $dispatch->tick();
        $dispatch->tick();
        $scheduled = SupervisionRun::where('origin', 'scheduled')->sole();
        self::assertSame($s->next_due, $scheduled->planned_at);
        $config = $this->config();
        $config['name'] = 'Otro nombre';
        app(ScheduleManager::class)->save($config, 'gestor', $s->id, 2);
        $queue->pop('replenishment')->fire();
        self::assertSame(['nombre' => 'Mañana'], $scheduled->fresh()->results);
        self::assertSame(1, $scheduled->fresh()->attempts);
        self::assertNotNull($scheduled->fresh()->duration_ms);
    }

    /**
     * Comprueba que el inicio es visible y que otra sesión SQLite puede escribir durante el análisis.
     * @return void
     */
    public function testDetectorRunsOutsideTransactionWithCommittedReservation(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'supervision-');
        $db = app('db');
        try {
            $db->purge('own');
            config(['database.connections.own.database' => $file]);
            app(PackageMigrator::class)->run();
            $peer = new \PDO('sqlite:'.$file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $peer->exec('PRAGMA busy_timeout=0');
            $executor = $this->detector();
            $first = $this->active();
            $second = $this->active();
            $dispatch = app(SupervisionDispatcher::class);
            $run = $dispatch->manual($first->id, 2, 'uno', (string)Str::uuid());
            $other = $dispatch->manual($second->id, 2, 'dos', (string)Str::uuid());
            $executor->during = function () use ($peer, $run, $db) {
                self::assertSame(0, $db->connection('own')->transactionLevel());
                $read = $peer->prepare('SELECT status FROM replenishment_supervision_runs WHERE id=?');
                $read->execute([$run->id]);
                self::assertSame('running', $read->fetchColumn());
                $read->closeCursor();
                $peer->exec('BEGIN IMMEDIATE');
                $peer->exec('ROLLBACK');
                app(SupervisionWorker::class)->handle($run->id, $run->token);
            };
            app(SupervisionWorker::class)->handle($run->id, $run->token);
            self::assertSame('completed', $run->fresh()->status, $run->fresh()->error ?? '');
            $executor->during = null;
            app(SupervisionWorker::class)->handle($other->id, $other->token);
            self::assertSame(2, $executor->calls);
        } finally {
            unset($peer);
            $db->purge('own');
            unlink($file);
        }
    }

    /**
     * El vencimiento exacto impide publicar aun con el mismo token y deja la causa final a la recuperación.
     * @return void
     */
    public function testExpiredWorkerCannotPublishBeforeRecovery(): void
    {
        $executor = $this->detector();
        $schedule = app(ScheduleManager::class)->save($this->config(), 'creador');
        $dispatcher = app(SupervisionDispatcher::class);
        $run = $dispatcher->manual($schedule->id, 1, 'operador', (string)Str::uuid());
        $worker = app(SupervisionWorker::class);
        $executor->during = function () use ($run) {
            CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC($run->fresh()->lease_until));
        };
        $worker->handle($run->id, $run->token);
        $worker->failed($run->id, $run->token, new \RuntimeException('Fallo tardío'));
        $waiting = $run->fresh();
        self::assertSame('running', $waiting->status);
        self::assertNull($waiting->counts);
        self::assertNull($waiting->results);
        self::assertNull($waiting->finished_at);
        self::assertNull($waiting->errors);
        $dispatcher->tick();
        $worker->handle($run->id, $run->token);
        $recovered = $run->fresh();
        self::assertSame('failed', $recovered->status);
        self::assertSame(['recovery'], array_column($recovered->errors, 'stage'));
        self::assertSame(1, $executor->calls);
    }

    /**
     * Una entrega pierde la facultad de confirmar cuando cambia su token, aunque continúe en curso y en plazo.
     * @return void
     */
    public function testReplacedTokenCannotPublishAfterAnalysis(): void
    {
        $executor = $this->detector();
        $schedule = $this->active();
        $run = app(SupervisionDispatcher::class)->manual($schedule->id, 2, 'operador', (string)Str::uuid());
        $replacement = (string)Str::uuid();
        $executor->during = function () use ($run, $replacement) {
            $run->fresh()->fill(['token' => $replacement])->save();
        };
        app(SupervisionWorker::class)->handle($run->id, $run->token);
        $current = $run->fresh();
        self::assertSame(1, $executor->calls);
        self::assertSame($replacement, $current->token);
        self::assertSame('running', $current->status);
        self::assertNull($current->counts);
        self::assertNull($current->results);
        self::assertNull($current->finished_at);
    }

    /**
     * Una transacción del llamador impide iniciar el análisis o consumir un intento.
     * @return void
     */
    public function testWorkerRejectsAmbientTransaction(): void
    {
        $executor = $this->detector();
        $schedule = $this->active();
        $run = app(SupervisionDispatcher::class)->manual($schedule->id, 2, 'operador', (string)Str::uuid());
        $connection = app('db')->connection('own');
        $connection->beginTransaction();
        try {
            app(SupervisionWorker::class)->handle($run->id, $run->token);
            self::fail('El trabajador debía rechazar la transacción del llamador.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('fuera de una transacción', $error->getMessage());
        } finally {
            $connection->rollBack();
        }
        self::assertSame(0, $executor->calls);
        self::assertSame('queued', $run->fresh()->status);
        self::assertSame(0, $run->fresh()->attempts);
    }

    private array $calls = [];
    private array $salesReads = [];
    private array $stock = ['0001' => '0', 'A-2' => '5'];
    private array $units = [];
    private string $dailyGross = '1';
    private bool $expireSecondLease = false;
    private ?\Closure $duringSales = null;
    private ?\Closure $duringParameters = null;

    /** Monta el calendario y los adaptadores comerciales observables en las conexiones temporales.
     * @return array Programación, política, selección, administrador y despachador. */
    private function salesSupervision(): array
    {
        config(['replenishment.supervision_location' => 'global', 'app.timezone' => 'America/Caracas']);
        $this->app->forgetInstance(ExecutorRegistry::class);
        $policy = Policy::create(['name' => 'Compras', 'active' => true, 'analysis_days' => 30, 'target_coverage_days' => 15,
            'default_lead_time_days' => 3, 'minimum_history_days' => 2, 'seasonal_minimum_years' => 2,
            'forecast_horizon_days' => 30, 'service_level' => '0.90']);
        $supplierSource = $this->createMock(\Asisnet\Replenishment\Contracts\SupplierSource::class);
        $supplierSource->method('find')->willReturnCallback(fn ($id) => new \Asisnet\Replenishment\DTO\SupplierData($id, 'Proveedor '.$id));
        config(['replenishment.adapters.suppliers' => $supplierSource::class]);
        $this->app->instance($supplierSource::class, $supplierSource);
        $unit = \Asisnet\Replenishment\Models\PurchaseUnit::create(['code' => 'CAJA', 'name' => 'Caja']);
        foreach ([['0001','S'], ['A-2','S'], ['oculto','S'], ['otro','T']] as [$code,$supplier]) {
            $relation = ProductSupplier::create(['product_id' => $code, 'supplier_id' => $supplier]);
            if (in_array($code, ['0001', 'A-2'], true)) {
                \Asisnet\Replenishment\Models\SupplierPresentation::create([
                    'product_supplier_id' => $relation->id, 'purchase_unit_id' => $unit->id, 'base_units_per_package' => '10',
                    'minimum_packages' => '0', 'package_multiple' => '1', 'revision' => 1, 'active' => true]);
            }
        }
        $manager = app(ScheduleManager::class);
        $config = $this->config();
        $config['event_type'] = 'replenishment_needed';
        $config['scope'] = 'selected';
        $config['products'] = ['0001','A-2'];
        $config['suppliers'] = ['S'];
        $config['policy_id'] = $policy->id;
        $config['planning_options'] = ['allow_heuristic' => false, 'assume_no_incoming' => false, 'safety_units' => null];
        $schedule = $manager->save($config + ['suppliers' => ['S'], 'policy_id' => $policy->id], 'autor');
        $schedule = $manager->transition($schedule->id, 1, 'active', 'autor');
        $dispatcher = app(SupervisionDispatcher::class);
        $commercial = $this->createMock(CommercialHistorySource::class);
        $commercial->method('window')->willReturnCallback(function ($code, $location, $from, $until) {
            $this->salesReads[] = $code;
            $events = [];
            for ($date = $from; $date < $until; $date = $date->modify('+1 day')) {
                $events[] = new InventoryMovementData('FAC-'.$date->format('Ymd'), $code, $location, '01', '007',
                    'FAC', $date, $this->dailyGross, null, '999', null, null, null, null,
                    historicalSaleQuantity: $this->dailyGross, historicalSaleUnit: $this->units[$code] ?? 'UND');
            }
            if ($this->duringSales !== null) {
                ($this->duringSales)();
            }
            return new CommercialHistoryWindow($from, $from, $until, null, $events);
        });
        config(['replenishment.adapters.commercial_history' => $commercial::class]);
        $this->app->instance($commercial::class, $commercial);
        $sources = ['products' => ProductSource::class, 'inventory' => InventorySource::class,
            'inventory_parameters' => InventoryParameterSource::class, 'reservations' => ReservationSource::class,
            'purchase_history' => PurchaseHistorySource::class, 'purchases' => PurchaseSource::class];
        foreach ($sources as $key => $contract) {
            $source = $this->createMock($contract);
            config(['replenishment.adapters.'.$key => $source::class]);
            $this->app->instance($source::class, $source);
            if ($key === 'products') {
                $source->method('find')->willReturnCallback(fn ($id) => new ProductData($id, $id, $this->units[$id] ?? 'UND'));
            } elseif ($key === 'inventory') {
                $source->method('current')->willReturnCallback(function ($id, $location) {
                    self::assertSame(0, app('db')->connection('own')->transactionLevel());
                    return new InventoryData($id, $location, $this->stock[$id], CarbonImmutable::now());
                });
            } elseif ($key === 'inventory_parameters') {
                $source->method('read')->willReturnCallback(function ($products) use ($dispatcher) {
                    [$code] = $products;
                    $this->calls[] = $code;
                    if ($this->expireSecondLease && $this->calls === ['0001', 'A-2']) {
                        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(4));
                        $dispatcher->tick();
                    }
                    if ($this->duringParameters !== null) {
                        ($this->duringParameters)();
                    }
                    $values = array_fill_keys(InventoryParameterData::FIELDS, null);
                    $values['minimum'] = '2';
                    $values['reorder_point'] = '2';
                    return [$code => new InventoryParameterData($code, null, $this->units[$code] ?? 'UND', 0, $values)];
                });
            }
        }
        return [$schedule, $policy, $config, $manager, $dispatcher];
    }

    /**
     * Recorre el calendario y una cola SQLite con el planificador real; recupera una lectura cuya reserva venció.
     * @return void
     */
    public function testReplenishmentNeededResumesOneRunAndPublishesTotalsOnlyAtCompletion(): void
    {
        [$schedule, $policy, $config, $manager, $dispatcher] = $this->salesSupervision();
        $this->expireSecondLease = true;
        $zone = config('app.timezone');
        $cut = CarbonImmutable::now($zone)->startOfDay();
        $previous = app(CommercialSalesStore::class)->materialize('0001', 'global', $cut->subDays(30), $cut, $zone);
        $this->dailyGross = '2';
        $this->salesReads = [];
        $dispatcher->tick();
        self::assertSame(0, SupervisionRun::count());
        CarbonImmutable::setTestNow('2026-11-26 12:00 UTC');
        $dispatcher->tick();
        $dispatcher->tick();
        $run = SupervisionRun::sole();
        $nextDue = $schedule->fresh()->next_due;
        $queue = app('queue')->connection('testbroker');
        $work = fn () => $queue->pop('replenishment')->fire();
        $work(); // Fija la política y el alcance.
        $old = $run->fresh()->token;
        $work(); // Confirma el primer producto.
        app(SupervisionWorker::class)->handle($run->id, $old);
        self::assertSame(1, SupervisionProduct::count());
        self::assertNull($run->fresh()->counts);
        $work(); // Una reserva vencida pierde el derecho a confirmar el segundo producto.
        self::assertSame(1, SupervisionProduct::count());
        self::assertNull($run->fresh()->results);
        $preparedId = $run->fresh()->checkpoint['context']['statistics']['sales_run_id'];
        $this->stock['A-2'] = '2';
        $work(); // Reanuda desde el primer producto confirmado y lee el inventario actualizado.
        $work(); // Consolida el mismo run.
        $finished = $run->fresh();
        self::assertSame('completed', $finished->status, $finished->error ?? '');
        self::assertSame(['0001','A-2','A-2'], $this->calls);
        self::assertSame(['needed' => 2, 'not_needed' => 0, 'insufficient_data' => 0], $finished->counts);
        self::assertSame(['products' => 2], $finished->results);
        self::assertSame(['recovery'], array_column($finished->errors, 'stage'));
        $first = SupervisionProduct::where('product_id', '0001')->sole()->evidence;
        self::assertSame(['0001','A-2'], $this->salesReads);
        self::assertSame(3, CommercialSalesRun::count());
        self::assertNotEquals($previous->runId, $first['sales_run_id']);
        self::assertSame('1.000000', $previous->days[$cut->subDay()->toDateString()]['units']['UND']['gross_sales_units']);
        self::assertSame('60.000000', $first['plan']['history']['summary']['gross_sales_units']);
        self::assertSame($first['sales_run_id'], $first['plan']['demand_evidence']['window']['run_id']);
        self::assertSame('refreshed', $first['statistics_preparation']['origin']);
        self::assertTrue($first['signals']['stockout']);
        self::assertTrue($first['signals']['below_minimum']);
        self::assertSame('insufficient_data', $first['plan']['status']);
        self::assertNull($first['plan']['balance']['required']);
        $second = SupervisionProduct::where('product_id', 'A-2')->sole()->evidence;
        self::assertSame($preparedId, $second['sales_run_id']);
        self::assertFalse($second['signals']['below_minimum']);
        self::assertTrue($second['signals']['reorder_point_reached']);
        self::assertNull($second['signals']['projected_purchase']);
        self::assertNull($second['suggested_packages']);
        self::assertSame(1, SupervisionRun::count());
        self::assertNull($queue->pop('replenishment'));
        $manual = $dispatcher->manual($schedule->id, 2, 'operador', (string)Str::uuid());
        self::assertSame($nextDue, $schedule->fresh()->next_due);
        foreach (range(1, 4) as $delivery) {
            $work();
        }
        self::assertSame($finished->counts, $manual->fresh()->counts);
        self::assertSame('operador', SupervisionProduct::where('run_id', $manual->id)->firstOrFail()->evidence['plan']['actor_id']);

        // Con una política autorizada, demanda comparable y presentación vigente se conservan las cantidades del motor.
        $config['products'] = ['0001'];
        $config['planning_options'] = ['allow_heuristic' => true, 'safety_units' => '0', 'safety_unit' => 'UND'];
        $manager->save($config + ['policy_id' => $policy->id], 'autor', $schedule->id, 2);
        $projected = $dispatcher->manual($schedule->id, 3, 'operador', (string)Str::uuid());
        foreach (range(1, 3) as $delivery) {
            $work();
        }
        $evidence = SupervisionProduct::where('run_id', $projected->id)->sole()->evidence;
        self::assertSame(6, CommercialSalesRun::count());
        self::assertSame(['0001','A-2','0001','A-2','0001'], $this->salesReads);
        self::assertTrue($evidence['signals']['projected_purchase']);
        self::assertSame('36', (string)\Brick\Math\BigDecimal::of($evidence['required_base_units'])->stripTrailingZeros());
        self::assertSame('4', (string)\Brick\Math\BigDecimal::of($evidence['suggested_packages'])->stripTrailingZeros());
        self::assertSame('40', (string)\Brick\Math\BigDecimal::of($evidence['suggested_base_units'])->stripTrailingZeros());
    }

    /** El cambio de día durante la lectura revierte sólo la publicación pendiente. @return void */
    public function testDayChangeDuringCommercialRefresh(): void
    {
        // El cierre civil durante la siguiente lectura revierte esa publicación sin perder el primer producto.
        [$schedule, , , , $dispatcher] = $this->salesSupervision();
        $cut = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        CarbonImmutable::setTestNow($cut->addDay()->subSeconds(10));
        $work = fn () => app('queue')->connection('testbroker')->pop('replenishment')->fire();
        $overnight = $dispatcher->manual($schedule->id, 2, 'operador', (string)Str::uuid());
        $work();
        $work();
        $confirmed = SupervisionProduct::where('run_id', $overnight->id)->sole();
        $publications = CommercialSalesRun::count();
        $this->duringSales = fn () => CarbonImmutable::setTestNow($cut->addDay());
        $work();
        $stopped = $overnight->fresh();
        self::assertSame('failed', $stopped->status);
        self::assertStringContainsString('día operativo', $stopped->error);
        self::assertSame('0001', $stopped->checkpoint['context']['after']);
        self::assertSame($cut->toDateString(), $confirmed->evidence['operating_day']);
        self::assertSame($confirmed->id, SupervisionProduct::where('run_id', $stopped->id)->sole()->id);
        self::assertSame($publications, CommercialSalesRun::count());
        self::assertNull($stopped->counts);
    }

    /** Descarta el resultado si cambia la fecha tras preparar ventas y antes de confirmar inventario.
     * @return void */
    public function testDayChangeDuringInventoryObservation(): void
    {
        [$schedule, , , , $dispatcher] = $this->salesSupervision();
        $cut = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        CarbonImmutable::setTestNow($cut->addDay()->subSeconds(10));
        $run = $dispatcher->manual($schedule->id, 2, 'operador', (string)Str::uuid());
        $work = fn () => app('queue')->connection('testbroker')->pop('replenishment')->fire();
        $work();
        $work();
        $this->duringParameters = fn () => CarbonImmutable::setTestNow($cut->addDay());
        $work();
        $stopped = $run->fresh();
        self::assertSame('failed', $stopped->status);
        self::assertStringContainsString('día operativo', $stopped->error);
        self::assertNull($stopped->counts);
        self::assertSame('0001', SupervisionProduct::where('run_id', $run->id)->sole()->product_id);
        self::assertSame('A-2', $stopped->checkpoint['context']['statistics']['product_id']);
        self::assertSame('0001', $stopped->checkpoint['context']['after']);
    }

    /** Una entrega que empieza al día siguiente se detiene antes de volver a leer ventas. @return void */
    public function testDayChangeBeforeNextProduct(): void
    {
        [$schedule, , , , $dispatcher] = $this->salesSupervision();
        $midnight = CarbonImmutable::now('America/Caracas')->startOfDay()->addDay();
        CarbonImmutable::setTestNow($midnight->subSeconds(20));
        $run = $dispatcher->manual($schedule->id, 2, 'operador', (string)Str::uuid());
        $queue = app('queue')->connection('testbroker');
        $queue->pop('replenishment')->fire();
        $queue->pop('replenishment')->fire();
        CarbonImmutable::setTestNow($midnight);
        $queue->pop('replenishment')->fire();
        self::assertSame(['0001'], $this->salesReads);
        self::assertSame(['0001'], $this->calls);
        self::assertSame('failed', $run->fresh()->status);
        self::assertStringContainsString('día operativo', $run->fresh()->error);
        self::assertSame('0001', SupervisionProduct::where('run_id', $run->id)->sole()->product_id);
    }

    /** Un fallo al actualizar ventas impide calcular con una publicación anterior todavía compatible. @return void */
    public function testCommercialReadFailureDoesNotUseOlderPublication(): void
    {
        [$schedule, , , , $dispatcher] = $this->salesSupervision();
        $cut = CarbonImmutable::now('America/Caracas')->startOfDay();
        app(CommercialSalesStore::class)->materialize('0001', 'global', $cut->subDays(30), $cut, 'America/Caracas');
        $this->duringSales = static fn () => throw new \RuntimeException('Lectura interrumpida para la prueba');
        $run = $dispatcher->manual($schedule->id, 2, 'operador', (string)Str::uuid());
        $queue = app('queue')->connection('testbroker');
        $queue->pop('replenishment')->fire();
        $queue->pop('replenishment')->fire();
        self::assertSame(1, CommercialSalesRun::count());
        self::assertSame(['0001', '0001'], $this->salesReads);
        self::assertSame([], $this->calls);
        self::assertSame(0, SupervisionProduct::where('run_id', $run->id)->count());
        self::assertNull($run->fresh()->counts);
        self::assertNotEmpty($run->fresh()->errors);
    }

    /** Comprueba altas, bajas y revalidación de la política y de las identidades exactas. @return void */
    public function testDynamicEligibilityAndSpecificExclusions(): void
    {
        [$schedule, $policy, $config, $manager] = $this->salesSupervision();
        $edited = $config;
        unset($edited['planning_options']);
        $saved = $manager->save($edited, 'gestor', $schedule->id, $schedule->version);
        self::assertSame($config['planning_options'], $manager->configuration($saved)['planning_options']);
        $detector = app(ReplenishmentNeeded::class);
        $this->units['A-2'] = 'BOLS';
        $safety = array_replace($config, ['planning_options' => ['safety_units' => '0']]);
        self::assertCount(2, $manager->configuration($manager->save($safety, 'gestor'))['products']);
        $safety['products'] = ['A-2'];
        $safety['planning_options'] = ['safety_units' => '1', 'safety_unit' => 'BOLS'];
        self::assertSame('BOLS', $manager->configuration($manager->save($safety, 'gestor'))['planning_options']['safety_unit']);
        $safety['planning_options']['safety_unit'] = 'UND';
        try {
            $manager->save($safety, 'gestor');
            self::fail('Se aceptó seguridad positiva en otra unidad.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('unidad base', $error->getMessage());
        }
        $all = array_replace($config, ['scope' => 'all', 'products' => []]);
        self::assertSame(['0001', 'A-2'], $detector->prepare($all)['codes']);
        $presentation = \Asisnet\Replenishment\Models\SupplierPresentation::firstOrFail();
        $copy = $presentation->replicate();
        $copy->product_supplier_id = ProductSupplier::where('product_id', 'oculto')->sole()->id;
        $copy->save();
        self::assertSame(['0001', 'A-2', 'oculto'], $detector->prepare($all)['codes']);
        $checkpoint = $detector->prepare($config);
        $legacy = $checkpoint;
        unset($legacy['codes'], $legacy['supplier']);
        $legacy['upper_id'] = ProductSupplier::where('product_id', 'A-2')->sole()->id;
        $legacy['after'] = 'A-2';
        self::assertNull($detector->next($all, $legacy, 'gestor', CarbonImmutable::now(), static fn () => null));
        $presentation->active = false;
        $presentation->save();
        $excluded = $detector->next($config, $checkpoint, 'gestor', CarbonImmutable::now(), fn () => self::fail('Lectura comercial inesperada.'));
        self::assertSame('0001', $excluded['product_id']);
        self::assertSame('excluded', $excluded['classification']);
        self::assertEmpty($this->salesReads);
        foreach ([['suppliers' => []], ['suppliers' => ['S', 'T']], ['suppliers' => ['SIN']], ['policy_id' => null],
            ['products' => ['0001']], ['products' => ['otro']], ['planning_options' => ['safety_units' => '1', 'safety_unit' => 'BOLS']]] as $invalid) {
            try {
                $manager->save(array_replace($config, $invalid), 'gestor');
                self::fail('Se aceptó una configuración no elegible.');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        $policy->active = false;
        $policy->save();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('política activa');
        $detector->prepare($all);
    }

    /** Compara las mismas entradas y publicación de ventas en supervisión y planificación manual. @return void */
    public function testReferenceProductMatchesManualPlanningWithExplicitAssumptions(): void
    {
        [, $policy, $config, $manager] = $this->salesSupervision();
        $code = '002-023';
        $this->stock[$code] = '10';
        $this->units[$code] = 'BOLS';
        $this->dailyGross = '0.066';
        $relation = ProductSupplier::create(['product_id' => $code, 'supplier_id' => 'S']);
        $presentation = \Asisnet\Replenishment\Models\SupplierPresentation::firstOrFail()->replicate();
        $presentation->product_supplier_id = $relation->id;
        $presentation->save();
        $purchases = $this->createMock(PurchaseSource::class);
        $purchases->method('pendingFor')->willThrowException(new \InvalidArgumentException('Compras pendientes desconocidas.'));
        config(['replenishment.adapters.purchases' => $purchases::class]);
        $this->app->instance($purchases::class, $purchases);
        unset($config['planning_options']);
        $config['products'] = [$code];
        $config = $manager->configuration($manager->save($config, 'gestor'));
        $options = $config['planning_options'];
        self::assertTrue($options['allow_heuristic']);
        self::assertTrue($options['assume_no_incoming']);
        self::assertSame('0', $options['safety_units']);
        $day = CarbonImmutable::now($config['timezone'])->startOfDay();
        $detector = app(ReplenishmentNeeded::class);
        $item = $detector->next($config, $detector->prepare($config), 'gestor', $day, static fn () => null);
        $evidence = $item['evidence'];
        self::assertNotNull($evidence['sales_run_id']);
        $manual = app(\Asisnet\Replenishment\Services\PolicyDrivenPlanningService::class)->analyze($relation, $policy, 'global', $day,
            $options + ['presentation_id' => $presentation->id], 'gestor', $evidence['sales_run_id']);
        foreach (['base_unit', 'availability', 'balance', 'packages', 'demand_after_receipt', 'assumptions'] as $field) {
            self::assertSame($manual[$field], $evidence['plan'][$field]);
        }
        self::assertSame('BOLS', $evidence['unit']);
        self::assertTrue(\Brick\Math\BigDecimal::of($evidence['availability']['available'])->isEqualTo('10'));
        self::assertTrue(\Brick\Math\BigDecimal::of($manual['demand_after_receipt']['quantity'])->isEqualTo('0.99'));
        self::assertTrue(\Brick\Math\BigDecimal::of($evidence['required_base_units'])->isZero());
        self::assertTrue($manual['assumptions']['assume_no_incoming']);
        self::assertSame('not_needed', $item['classification']);
    }

    /** Comprueba el valor por defecto, el rango entero y la conservación de versiones históricas.
     * @return void */
    public function testSupplierLinkHistoryMonthsConfiguration(): void
    {
        $manager = app(ScheduleManager::class);
        $schedule = $manager->save($this->config(), 'gestor');
        self::assertSame(6, ScheduleVersion::sole()->configuration['history_months']);
        foreach (range(6,12) as $months) {
            $schedule = $manager->save($this->config() + ['history_months'=>$months], 'gestor', $schedule->id, $schedule->version);
            self::assertSame($months, $manager->configuration($schedule)['history_months']);
        }
        foreach ([5,13,'6.5','invalido',null] as $invalid) {
            try {
                $manager->save($this->config() + ['history_months'=>$invalid], 'gestor');
                self::fail('Se aceptó un período inválido.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('history_months', $e->getMessage());
            }
        }
        $legacy = SupervisionSchedule::create(['name'=>'Anterior','event_type'=>'missing_supplier_link','created_by'=>'gestor','status'=>'paused','version'=>1]);
        $old = ScheduleVersion::create(['schedule_id'=>$legacy->id,'version'=>1,'actor_id'=>'gestor','configuration'=>$this->config()]);
        self::assertSame(6, $manager->configuration($legacy)['history_months']);
        self::assertSame($this->config(), $old->fresh()->configuration);
        self::assertSame(1, $legacy->fresh()->version);
    }

    /** Evalúa con seis meses una versión antigua y descarta observaciones pendientes sin período verificable.
     * @return void */
    public function testSupplierLinkHistoryLegacyFrozenDay(): void
    {
        $source = $this->createMock(\Asisnet\Replenishment\Contracts\ProductSupplierEvidenceSource::class);
        $source->expects(self::once())->method('evidence')->with(['B'], '2024-02-29', '2024-09-01')
            ->willReturn(['B'=>['suppliers'=>[], 'diagnostics'=>[]]]);
        config(['replenishment.adapters.supplier_evidence'=>$source::class]);
        $this->app->instance($source::class,$source);
        $checkpoint = ['codes'=>['A','B'],'after'=>'A','continuation'=>['position'=>1, 'buffer'=>['B'=>['suppliers'=>[], 'diagnostics'=>['anterior']]]]];
        $detector = app(\Asisnet\Replenishment\Supervision\MissingSupplierLink::class);
        $result = $detector->next($this->config(), $checkpoint, 'gestor', CarbonImmutable::parse('2024-08-31', 'America/Caracas'), fn () => null);
        self::assertSame([], $result['evidence']['diagnostics']);
        self::assertSame(['history_months'=>6,'from'=>'2024-02-29','until_exclusive'=>'2024-09-01'], $result['evidence']['history_period']);
    }

    /** Comprueba límites y preservación de comparaciones congeladas al deshabilitar las nuevas.
     * @return void */
    public function testProductExclusionRulesAndVersioning(): void
    {
        $manager = app(ScheduleManager::class);
        $config = $this->config();
        $rules = [['field'=>'producto','operator'=>'>','value'=>'001'],['field'=>'producto','operator'=>'<','value'=>'10']];
        foreach ([$rules[0], $rules[1], ['field'=>'producto','operator'=>'IN','values'=>[]],
            ['field'=>'otro','operator'=>'=','value'=>'x'], ['field'=>'producto','operator'=>'SQL','value'=>'x'],
            ['field'=>'producto','operator'=>'LIKE','value'=>' '], ['field'=>'producto','operator'=>'LIKE','value'=>str_repeat('x',201)],
            ['field'=>'producto','operator'=>'IN','values'=>[1]], ['field'=>'producto','operator'=>'=','value'=>'A','sql'=>'1=1']] as $invalid) {
            try {
                $manager->save($config + ['exclusions'=>[$invalid]], 'operador');
                self::fail('Se aceptó una regla inválida.');
            } catch (\InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        config(['replenishment.supervision_allow_product_comparison'=>true]);
        try {
            $manager->save($config + ['exclusions'=>[array_replace($rules[0], ['field'=>'descripcio'])]], 'operador');
            self::fail('Se aceptó una comparación de descripción.');
        } catch (\InvalidArgumentException $e) {
            self::assertNotEmpty($e->getMessage());
        }
        $schedule = $manager->save($config + ['exclusions'=>$rules], 'operador');
        config(['replenishment.supervision_allow_product_comparison'=>false]);
        $kept = $manager->save($config + ['exclusions'=>$rules], 'operador', $schedule->id, 1);
        self::assertSame($rules,$manager->configuration($kept)['exclusions']);
        try {
            $manager->save($config + ['exclusions'=>[array_replace($rules[0], ['value'=>'1'])]], 'operador', $schedule->id, 2);
            self::fail('Se aceptó una comparación nueva con código numéricamente equivalente.');
        } catch (\InvalidArgumentException $e) {
            self::assertNotEmpty($e->getMessage());
        }
        $cleared = $manager->save($config + ['exclusions'=>[]], 'operador', $schedule->id, 2);
        self::assertSame([], $manager->configuration($cleared)['exclusions']);
        self::assertSame($rules, ScheduleVersion::where('schedule_id',$schedule->id)->where('version',1)->sole()->configuration['exclusions']);
    }

    /** Contrasta comodines Unicode, acentos, operadores exactos y orden textual sin depender del motor SQL.
     * @return void */
    public function testProductExclusionMatching(): void
    {
        $names = ['002'=>'ZZ[Á]','10'=>'yyRepuesto','2'=>'Pieza','0002'=>'zza','9'=>'Repuestó'];
        $source = $this->createMock(\Asisnet\Replenishment\Contracts\ProductDescriptionSource::class);
        $source->expects(self::once())->method('descriptions')->willReturn($names);
        config(['replenishment.adapters.product_descriptions'=>$source::class]);
        $this->app->instance($source::class,$source);
        $rules = [
            ['field'=>'descripcio','operator'=>'LIKE','value'=>'zz%'], ['field'=>'descripcio','operator'=>'LIKE','value'=>'yy%'],
            ['field'=>'producto','operator'=>'=','value'=>'002'], ['field'=>'producto','operator'=>'IN','values'=>['002','10']],
            ['field'=>'producto','operator'=>'>','value'=>'10'], ['field'=>'producto','operator'=>'<','value'=>'10'],
            ['field'=>'descripcio','operator'=>'LIKE','value'=>'%[_]'], ['field'=>'descripcio','operator'=>'LIKE','value'=>'%repuesto%'],
        ];
        $expected = ['002'=>[0,2,3,5,6],'10'=>[1,3,7],'2'=>[4],'0002'=>[0,5],'9'=>[4]];
        $page = array_map('strval',array_keys($names));
        $checkpoint = [];
        foreach ($page as $code) {
            $item = app(\Asisnet\Replenishment\Supervision\ProductExclusions::class)->screen(['exclusions'=>$rules],$checkpoint,$code,$page,
                fn () => self::fail('El producto debía quedar excluido.'));
            self::assertSame(array_map(fn ($i) => $rules[$i], $expected[$code]), $item['evidence']['matched_rules']);
            $checkpoint['continuation'] = $item['continuation'];
        }
    }

    /** Recorre los tres detectores, con selección expresa, edición posterior y recuperación de una lectura incompleta.
     * @return void */
    public function testProductExclusionsAcrossEventsAndRecovery(): void
    {
        [,,$commercial,$manager,$dispatcher] = $this->salesSupervision();
        $codes = ['0001','A-2'];
        $rule = ['field'=>'descripcio','operator'=>'LIKE','value'=>'zz%'];
        $calls = 0;
        $names = $this->createMock(\Asisnet\Replenishment\Contracts\ProductDescriptionSource::class);
        $names->method('descriptions')->willReturnCallback(function ($page) use (&$calls,$codes) {
            self::assertSame(0, app('db')->connection('own')->transactionLevel());
            self::assertSame($codes, $page);
            $calls++;
            return ['0001'=>'Artículo normal','A-2'=>$calls === 1 ? null : 'ZZ especial'];
        });
        $history = $this->createMock(\Asisnet\Replenishment\Contracts\ProductSupplierEvidenceSource::class);
        $history->method('codePages')->willReturn([$codes]);
        $history->expects(self::once())->method('evidence')->with(['0001'], self::anything(), self::anything())
            ->willReturn(['0001'=>['suppliers'=>[],'diagnostics'=>[['reason'=>'no_identified_supplier']]]]);
        foreach (['product_descriptions'=>$names,'supplier_evidence'=>$history] as $key=>$source) {
            config(['replenishment.adapters.'.$key=>$source::class]);
            $this->app->instance($source::class,$source);
        }
        $this->app->forgetInstance(ExecutorRegistry::class);
        $dispatcher = app(SupervisionDispatcher::class);
        $queue = app('queue')->connection('testbroker');
        $work = fn () => $queue->pop('replenishment')->fire();
        foreach (['replenishment_needed'=>'needed','missing_presentation'=>'configured','missing_supplier_link'=>'insufficient_data'] as $event=>$normal) {
            $config = $event === 'replenishment_needed' ? $commercial : array_replace($this->config(), ['event_type'=>$event,'scope'=>'selected','products'=>$codes]);
            $schedule = $manager->save($config + ['exclusions'=>[$rule]], 'gestor');
            $run = $dispatcher->manual($schedule->id, 1, 'gestor', (string)Str::uuid());
            $work();
            $manager->save($config + ['exclusions'=>[]], 'gestor', $schedule->id, 1);
            $stale = $run->fresh()->token;
            $work();
            if ($event === 'replenishment_needed') {
                self::assertSame(0, SupervisionProduct::where('run_id',$run->id)->count());
                self::assertStringContainsString('descripción', $run->fresh()->errors[0]['message']);
                $dispatcher->tick();
                $work();
            }
            app(SupervisionWorker::class)->handle($run->id, $stale);
            $work();
            $work();
            self::assertSame('completed', $run->fresh()->status);
            self::assertSame(1, $run->fresh()->counts['excluded']);
            self::assertSame(1, $run->fresh()->counts[$normal]);
            $products = SupervisionProduct::where('run_id',$run->id)->get()->keyBy('product_id');
            self::assertCount(2, $products);
            self::assertSame($normal,$products['0001']->classification);
            self::assertSame('excluded',$products['A-2']->classification);
            $evidence = $products['A-2']->evidence;
            self::assertSame([$rule],$evidence['matched_rules']);
            self::assertSame('ZZ especial',$evidence['product_name']);
            self::assertSame(1,$evidence['schedule_version']);
            self::assertSame($schedule->id,$evidence['schedule_id']);
        }
        self::assertSame(['0001'], $this->salesReads);
        self::assertSame(4, $calls);
    }

    /** Comprueba bloques enteros excluidos y mixtos en el catálogo, sin precargar compras de los excluidos.
     * @return void */
    public function testProductExclusionCatalogBlocks(): void
    {
        $codes = array_map(fn ($i) => sprintf('%03d',$i),range(1,23));
        $allowed = ['012','020','021'];
        $names = $this->createMock(\Asisnet\Replenishment\Contracts\ProductDescriptionSource::class);
        $lookups = [];
        $names->method('descriptions')->willReturnCallback(function ($page) use (&$lookups,$allowed) {
            $lookups[] = $page;
            return array_combine($page,array_map(fn ($code) => in_array($code,$allowed,true) ? 'Normal' : 'ZZ', $page));
        });
        $source = $this->createMock(\Asisnet\Replenishment\Contracts\ProductSupplierEvidenceSource::class);
        $source->method('codePages')->willReturn([$codes]);
        $purchases = [];
        $source->method('evidence')->willReturnCallback(function ($page) use (&$purchases) {
            $purchases[] = $page;
            return array_fill_keys($page,['suppliers'=>[], 'diagnostics'=>[]]);
        });
        foreach (['product_descriptions'=>$names,'supplier_evidence'=>$source] as $key=>$adapter) {
            config(['replenishment.adapters.'.$key=>$adapter::class]);
            $this->app->instance($adapter::class,$adapter);
        }
        $detector = app(\Asisnet\Replenishment\Supervision\MissingSupplierLink::class);
        $config = $this->config() + ['exclusions'=>[['field'=>'descripcio','operator'=>'LIKE','value'=>'zz%']]];
        $cursor = $detector->prepare($config);
        $seen = [];
        while ($row = $detector->next($config,$cursor,'gestor',CarbonImmutable::now(),fn () => null)) {
            $cursor['after'] = $row['product_id'];
            $cursor['continuation'] = $row['continuation'];
            $seen[] = $row['product_id'];
            self::assertSame(in_array($row['product_id'],$allowed,true) ? 'insufficient_data' : 'excluded', $row['classification']);
        }
        self::assertSame($codes,$seen);
        self::assertSame(array_chunk($codes,10),$lookups);
        self::assertSame([['012','020'],['021']],$purchases);
    }

    /** Comprueba la decisión inmutable, las entregas por destinatario y la pérdida de respuesta tras iniciar SMTP.
     * @return void */
    public function testSupervisionMailDecisionsAndDuplicateDelivery(): void
    {
        $detector = $this->detector();
        $schedule = $this->active();
        $dispatcher = app(SupervisionDispatcher::class);
        $mail = app(\Asisnet\Replenishment\Supervision\SupervisionMail::class);
        $notices = \Asisnet\Replenishment\Models\SupervisionNotice::class;
        $queue = app('queue')->connection('testbroker');
        $work = fn () => $queue->pop('replenishment')->fire();
        $key = (string)Str::uuid();
        $manual = $dispatcher->manual($schedule->id,2,'operador',$key);
        self::assertFalse($manual->mail_requested);
        self::assertFalse($dispatcher->manual($schedule->id,2,'operador',$key,true)->mail_requested);
        $work();
        self::assertSame(0,$notices::count());
        $yes = $dispatcher->manual($schedule->id,2,'operador',(string)Str::uuid(),true);
        self::assertTrue($yes->mail_requested);
        self::assertSame($schedule->next_due,$schedule->fresh()->next_due);
        $mail->dispatchDue();
        self::assertNull($queue->pop('replenishment-mail'));
        $work();
        self::assertSame(2,$notices::where('run_id',$yes->id)->count());
        CarbonImmutable::setTestNow('2026-11-26 12:00 UTC');
        $dispatcher->tick();
        $scheduled = SupervisionRun::where('origin','scheduled')->sole();
        self::assertTrue($scheduled->mail_requested);
        $config = array_replace($this->config(),['recipients'=>['nuevo@example.test']]);
        app(ScheduleManager::class)->save($config,'gestor',$schedule->id,2);
        self::assertSame(0,$notices::where('run_id',$scheduled->id)->count());
        $work();
        self::assertSame(['uno@example.test','dos@example.test'],$notices::where('run_id',$scheduled->id)->orderBy('id')->pluck('recipient')->all());
        self::assertSame(2,$notices::where('run_id',$scheduled->id)->first()->version);
        $calls = 0;
        $adapter = $this->createMock(\Asisnet\Replenishment\Contracts\SupervisionMailTransport::class);
        $adapter->method('prepare')->willReturnCallback(function ($notice) use ($mail,&$calls) {
            self::assertSame(0,app('db')->connection('own')->transactionLevel());
            return function () use ($mail,$notice,&$calls) {
                self::assertSame(0,app('db')->connection('own')->transactionLevel());
                self::assertSame('sending',$notice->fresh()->status);
                self::assertNull($notice->fresh()->accepted_at);
                $mail->deliver($notice->id,$notice->token);
                $calls++;
                if ($notice->recipient === 'dos@example.test') {
                    throw new \RuntimeException('Secreto simulado del transporte');
                }
                return true;
            };
        });
        config(['replenishment.supervision_mail_transport'=>$adapter::class]);
        $this->app->instance($adapter::class,$adapter);
        $mail->dispatchDue();
        $mail->dispatchDue();
        $first = $notices::orderBy('id')->first();
        $token = $first->token;
        foreach (range(1,4) as $i) {
            $queue->pop('replenishment-mail')->fire();
        }
        $mail->deliver($first->id,$token);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHour());
        $mail->dispatchDue();
        self::assertNull($queue->pop('replenishment-mail'));
        self::assertSame(4,$calls);
        self::assertSame(2,$notices::where('status','sent')->whereNotNull('accepted_at')->count());
        self::assertSame(2,$notices::where('status','uncertain')->whereNull('accepted_at')->count());
        self::assertStringNotContainsString('Secreto',$notices::where('status','uncertain')->first()->last_error);
        self::assertSame(3,$detector->calls);
        self::assertSame('completed',$scheduled->fresh()->status);
        $detector->fail = true;
        $failed = $dispatcher->manual($schedule->id,3,'operador',(string)Str::uuid(),true);
        $work();
        self::assertSame('failed',$failed->fresh()->status);
        self::assertSame(0,$notices::where('run_id',$failed->id)->count());
    }

    /** Un rechazo explícito del transporte queda fallido sin repetir la ejecución ni el mensaje.
     * @return void */
    public function testSupervisionMailExplicitRefusal(): void
    {
        $executor = $this->detector();
        $schedule = $this->active();
        $run = app(SupervisionDispatcher::class)->manual($schedule->id,2,'operador',(string)Str::uuid(),true);
        $queue = app('queue')->connection('testbroker');
        $queue->pop('replenishment')->fire();
        $adapter = $this->createMock(\Asisnet\Replenishment\Contracts\SupervisionMailTransport::class);
        $adapter->method('prepare')->willReturn(fn () => false);
        $this->app->instance($adapter::class,$adapter);
        config(['replenishment.supervision_mail_transport'=>$adapter::class]);
        $mail = app(\Asisnet\Replenishment\Supervision\SupervisionMail::class);
        $mail->dispatchDue();
        $queue->pop('replenishment-mail')->fire();
        $queue->pop('replenishment-mail')->fire();
        $mail->dispatchDue();
        self::assertSame(2,\Asisnet\Replenishment\Models\SupervisionNotice::where('status','failed')->whereNotNull('transport_at')->whereNull('accepted_at')->count());
        self::assertNull($queue->pop('replenishment-mail'));
        self::assertSame('completed',$run->fresh()->status);
        self::assertSame(1,$executor->calls);
    }

    /** Verifica el límite previo a SMTP y la recuperación conservadora ante la caída del proceso durante la transmisión.
     * @return void */
    public function testSupervisionMailRetriesAndInterruptedTransport(): void
    {
        $this->detector();
        $schedule = $this->active();
        app(SupervisionDispatcher::class)->manual($schedule->id,2,'operador',(string)Str::uuid(),true);
        $queue = app('queue')->connection('testbroker');
        $queue->pop('replenishment')->fire();
        $mail = app(\Asisnet\Replenishment\Supervision\SupervisionMail::class);
        $model = \Asisnet\Replenishment\Models\SupervisionNotice::class;
        $mail->dispatchDue();
        $lost = $model::orderBy('id')->first();
        $lost->fill(['transport_at'=>CarbonImmutable::now()->timestamp,'status'=>'sending'])->save();
        $queue->pop('replenishment-mail')->delete();
        $queue->pop('replenishment-mail')->fire();
        foreach ([16,5] as $minutes) {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes($minutes));
            $mail->dispatchDue();
            $queue->pop('replenishment-mail')->fire();
        }
        self::assertSame('uncertain',$lost->fresh()->status);
        $failed = $model::where('status','failed')->sole();
        self::assertSame(3,$failed->attempts);
        self::assertNull($failed->transport_at);
        self::assertNull($failed->accepted_at);
    }

    /** Recorre el catálogo congelado, clasifica parejas y recupera un fallo del ERP sin perder el cursor.
     * @return void */
    public function testMissingSupplierLinkPairsAndRecovery(): void
    {
        $catalog = array_map(fn ($n) => sprintf('%03d',$n), range(1,11));
        $source = $this->createMock(\Asisnet\Replenishment\Contracts\ProductSupplierEvidenceSource::class);
        $source->method('codePages')->willReturnCallback(function ($selected) use (&$catalog) {
            self::assertSame(0, app('db')->connection('own')->transactionLevel());
            return array_chunk($selected === null ? $catalog : array_values(array_intersect($selected,$catalog)), 4);
        });
        $reads = [];
        $source->method('evidence')->willReturnCallback(function ($codes, $from, $until) use (&$reads) {
            self::assertSame('2026-02-26', $from);
            self::assertSame('2026-11-27', $until);
            self::assertSame(0, app('db')->connection('own')->transactionLevel());
            $reads[] = $codes;
            if (count($reads) === 2) {
                throw new \RuntimeException('ERP interrumpido.');
            }
            $items = [];
            foreach ($codes as $code) {
                $docs = [['kind'=>'order','document'=>'800','number'=>'00000001','date'=>'2026-09-02']];
                $supplier = ['id'=>'S','name'=>'Proveedor','from_master'=>$code!=='004','documents'=>in_array($code,['003','004'],true)?$docs:[]];
                $items[$code] = ['product_name'=>$code, 'master_supplier'=>$supplier['from_master']?'S':null,
                    'suppliers'=>$code==='005'?[]:[$supplier], 'diagnostics'=>$code==='005'?[['reason'=>'unverified_supplier']]:[]];
            }
            return $items;
        });
        config(['replenishment.adapters.supplier_evidence'=>$source::class]);
        $this->app->instance($source::class,$source);
        $this->app->forgetInstance(ExecutorRegistry::class);
        ProductSupplier::create(['product_id'=>'001','supplier_id'=>'OTRO']);
        ProductSupplier::create(['product_id'=>'002','supplier_id'=>'S','active'=>false]);
        ProductSupplier::create(['product_id'=>'003','supplier_id'=>'S']);
        $manager = app(ScheduleManager::class);
        $schedule = $manager->save($this->config() + ['history_months'=>9],'gestor');
        $manager->transition($schedule->id,1,'active','gestor');
        CarbonImmutable::setTestNow('2026-11-26 12:00 UTC');
        $dispatcher = app(SupervisionDispatcher::class);
        $dispatcher->tick();
        $dispatcher->tick();
        $run = SupervisionRun::sole();
        $queue = app('queue')->connection('testbroker');
        $work = fn () => $queue->pop('replenishment')->fire();
        $work();
        $catalog[] = '001-A';
        $old = $run->fresh()->token;
        foreach (range(1,10) as $i) {
            $work();
        }
        $work();
        self::assertSame(10, SupervisionProduct::count());
        self::assertNull($run->fresh()->counts);
        self::assertNotEmpty($run->fresh()->errors);
        $manager->save($this->config() + ['history_months'=>12], 'gestor', $schedule->id, 2);
        CarbonImmutable::setTestNow('2026-11-27 01:00 UTC');
        $dispatcher->tick();
        app(SupervisionWorker::class)->handle($run->id,$old);
        $work();
        $work();
        self::assertSame(['missing_supplier_link'=>9,'linked'=>1,'insufficient_data'=>1],$run->fresh()->counts);
        self::assertSame([10,1,1],array_map('count',$reads));
        self::assertSame(['011'],$reads[2]);
        $items = SupervisionProduct::all()->keyBy('product_id');
        self::assertCount(11,$items);
        self::assertSame(['history_months'=>9,'from'=>'2026-02-26','until_exclusive'=>'2026-11-27'], $items['011']->evidence['history_period']);
        self::assertFalse($items->has('001-A'));
        self::assertSame('missing_link',$items['001']->evidence['suppliers'][0]['link_status']);
        self::assertSame('inactive_link',$items['002']->evidence['suppliers'][0]['link_status']);
        self::assertSame('both',$items['003']->evidence['suppliers'][0]['origin']);
        self::assertSame('history',$items['004']->evidence['suppliers'][0]['origin']);
        self::assertSame(1, SupervisionRun::count());
        self::assertContains('001-A',app(ExecutorRegistry::class)->get('missing_supplier_link')->prepare($this->config())['codes']);
    }

    /** Comprueba las causas específicas en los datos propios, incluso ante valores históricos dañados. @return void */
    public function testMissingPresentationReasons(): void
    {
        $unit = \Asisnet\Replenishment\Models\PurchaseUnit::create(['code'=>'CJ', 'name'=>'Caja']);
        $other = \Asisnet\Replenishment\Models\PurchaseUnit::create(['code'=>'PQ', 'name'=>'Paquete']);
        $inactive = \Asisnet\Replenishment\Models\PurchaseUnit::create(['code'=>'IN', 'name'=>'Inactiva', 'active'=>false]);
        $expected = ['A'=>['no_presentation'], 'B'=>['presentation_inactive'], 'C'=>['ambiguous_presentations'],
            'D'=>['invalid_factor','invalid_minimum','invalid_multiple'], 'E'=>['unit_inactive'], 'F'=>['unit_missing'], 'G'=>[]];
        foreach ($expected as $code => $reasons) {
            $link = ProductSupplier::create(['product_id'=>$code, 'supplier_id'=>'S']);
            if ($code === 'A') {
                continue;
            }
            $values = ['product_supplier_id'=>$link->id, 'purchase_unit_id'=>$code === 'E' ? $inactive->id : $unit->id,
                'base_units_per_package'=>'1', 'minimum_packages'=>'0', 'package_multiple'=>'1'];
            $presentation = \Asisnet\Replenishment\Models\SupplierPresentation::create($values);
            if ($code === 'B') {
                \Asisnet\Replenishment\Models\SupplierPresentation::create($values + ['revision'=>2, 'active'=>false]);
            } elseif ($code === 'C') {
                \Asisnet\Replenishment\Models\SupplierPresentation::create(array_replace($values, ['purchase_unit_id'=>$other->id]));
            } elseif ($code === 'G') {
                \Asisnet\Replenishment\Models\SupplierPresentation::create(array_replace($values, ['purchase_unit_id'=>$other->id, 'active'=>false]));
            } elseif ($code === 'D') {
                $presentation->newQuery()->whereKey($presentation->id)->update(['base_units_per_package'=>'ilegible', 'minimum_packages'=>'-1', 'package_multiple'=>'0']);
            } elseif ($code === 'F') {
                $schema = $presentation->getConnection()->getSchemaBuilder();
                $schema->withoutForeignKeyConstraints(fn () => $presentation->newQuery()->whereKey($presentation->id)->update(['purchase_unit_id'=>999]));
            }
        }
        ProductSupplier::create(['product_id'=>'OCULTO', 'supplier_id'=>'S', 'active'=>false]);
        $detector = app(ExecutorRegistry::class)->get('missing_presentation');
        $config = ['scope'=>'all', 'suppliers'=>[]];
        $cursor = $detector->prepare($config);
        $next = fn ($cursor) => $detector->next($config, $cursor, 'gestor', CarbonImmutable::now(), fn () => self::fail('Preparación de ventas inesperada.'));
        $own = app('db')->connection('own');
        $own->enableQueryLog();
        foreach ($expected as $code => $reasons) {
            $own->flushQueryLog();
            $item = $next($cursor);
            self::assertLessThanOrEqual(4, count($own->getQueryLog()));
            self::assertSame($code, $item['product_id']);
            self::assertSame($reasons, $item['evidence']['links'][0]['reasons']);
            self::assertSame($reasons ? 'missing_presentation' : 'configured', $item['classification']);
            if ($code === 'B') {
                self::assertSame([2], array_column($item['evidence']['links'][0]['presentations'], 'revision'));
            }
            $cursor['after'] = $code;
        }
        self::assertNull($next($cursor));
    }

    /** Recupera una entrega perdida y consolida una observación por producto con sus proveedores. @return void */
    public function testMissingPresentationRecoveryAndCounts(): void
    {
        $unit = \Asisnet\Replenishment\Models\PurchaseUnit::create(['code'=>'CJ', 'name'=>'Caja']);
        foreach ([['A','S'], ['A','T'], ['A','U'], ['A','FUERA'], ['B','T'], ['C','T']] as [$code,$supplier]) {
            $link = ProductSupplier::create(['product_id'=>$code, 'supplier_id'=>$supplier]);
            if ($code === 'B' || $supplier === 'U') {
                \Asisnet\Replenishment\Models\SupplierPresentation::create(['product_supplier_id'=>$link->id,'purchase_unit_id'=>$unit->id,
                    'base_units_per_package'=>'1','minimum_packages'=>'0','package_multiple'=>'1']);
            }
        }
        $manager = app(ScheduleManager::class);
        $config = array_replace($this->config(), ['event_type'=>'missing_presentation','scope'=>'selected','products'=>['A','B'],'suppliers'=>['S','T','U']]);
        $schedule = $manager->save($config, 'autor');
        $schedule = $manager->transition($schedule->id, 1, 'active', 'autor');
        $dispatcher = app(SupervisionDispatcher::class);
        CarbonImmutable::setTestNow('2026-11-26 12:00 UTC');
        $dispatcher->tick();
        $dispatcher->tick();
        $run = SupervisionRun::sole();
        $queue = app('queue')->connection('testbroker');
        $work = fn () => $queue->pop('replenishment')->fire();
        $work();
        $work();
        self::assertSame(0, \Asisnet\Replenishment\Models\SupervisionNotice::where('run_id',$run->id)->count());
        $first = SupervisionProduct::sole();
        self::assertSame('A', $first->product_id);
        self::assertSame(2, $first->evidence['affected_links']);
        self::assertSame(['S','T','U'], array_column($first->evidence['links'],'supplier_id'));
        $stale = $run->fresh()->token;
        $queue->pop('replenishment')->delete();
        CarbonImmutable::setTestNow('2026-11-26 12:16 UTC');
        $dispatcher->tick();
        app(SupervisionWorker::class)->handle($run->id, $stale);
        self::assertSame(1, SupervisionProduct::count());
        $work();
        $work();
        self::assertSame('completed', $run->fresh()->status);
        self::assertSame(2, \Asisnet\Replenishment\Models\SupervisionNotice::where('run_id',$run->id)->where('status','pending')->count());
        self::assertSame(['missing_presentation'=>1,'configured'=>1], $run->fresh()->counts);
        self::assertSame($first->evidence, $first->fresh()->evidence);
        self::assertSame(2, SupervisionProduct::count());
        self::assertSame(1, SupervisionRun::count());
        self::assertSame(0, CommercialSalesRun::count());
        $nextDue = $schedule->fresh()->next_due;
        $manual = $dispatcher->manual($schedule->id, 2, 'gestor', (string)Str::uuid());
        self::assertSame('queued', $manual->status);
        self::assertSame($nextDue, $schedule->fresh()->next_due);
    }

    /** Distingue déficit probado, redondeo del motor, unidad incompatible e información insuficiente. @return void */
    public function testReplenishmentSignalEvidence(): void
    {
        $detector = app(ReplenishmentNeeded::class);
        $today = CarbonImmutable::now()->startOfDay();
        $stock = ['observedAt' => $today->toIso8601String(), 'onHand' => '10', 'available' => '2.000001'];
        $values = array_fill_keys(InventoryParameterData::FIELDS, null);
        $values['minimum'] = $values['reorder_point'] = '2';
        $parameters = new InventoryParameterData('0001', null, 'UND', null, $values);
        $evaluate = fn ($plan, $unit = 'UND') => $detector->classify('0001', $unit, $stock, $parameters, $plan, $today);
        $result = $evaluate(['balance' => ['required' => '0.000001'], 'packages' => ['packages' => '1','base_units' => '10']]);
        self::assertSame(['projected_purchase'], $result['evidence']['reasons']);
        self::assertSame('10', $result['evidence']['suggested_base_units']);
        self::assertSame('not_needed', $evaluate(['balance' => ['required' => '0']])['classification']);
        self::assertSame('insufficient_data', $evaluate([])['classification']);
        self::assertNull($evaluate([], 'KG')['evidence']['signals']['below_minimum']);
        $deficit = $evaluate(['projected_stock_at_end_without_purchase' => '-1']);
        self::assertTrue($deficit['evidence']['signals']['projected_purchase']);
        self::assertNull($deficit['evidence']['suggested_base_units']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('política activa');
        $detector->prepare($this->config());
    }

    /**
     * Comprueba recuperación acotada de cola perdida y cierre seguro de trabajador interrumpido.
     * @return void
     */
    public function testRecoveryAndFailure(): void
    {
        $executor = $this->detector();
        $executor->fail = true;
        $s = app(ScheduleManager::class)->save($this->config(), 'creador');
        $dispatch = app(SupervisionDispatcher::class);
        config(['replenishment.supervision_queue_connection' => 'sync']);
        $run = $dispatch->manual($s->id, 1, 'operador', (string)Str::uuid());
        self::assertStringContainsString('asíncrona', $run->error);
        $old = $run->token;
        config(['replenishment.supervision_queue_connection' => 'testbroker']);
        CarbonImmutable::setTestNow('2026-11-26 12:15 UTC');
        $dispatch->tick();
        app(SupervisionWorker::class)->handle($run->id, $old);
        self::assertSame(0, $executor->calls);
        app('queue')->connection('testbroker')->pop('replenishment')->fire();
        self::assertSame(2, $run->fresh()->deliveries);
        self::assertSame('failed', $run->fresh()->status);
        self::assertSame('Fallo de prueba controlado', $run->fresh()->error);
        self::assertSame(['dispatch','executor'], array_column($run->fresh()->errors, 'stage'));
        self::assertNull($run->fresh()->counts);
        $interrupted = $dispatch->manual($s->id, 1, 'operador', (string)Str::uuid());
        $interrupted->fill(['status' => 'running','attempts' => 1,'started_at' => 1,'lease_until' => 2])->save();
        $dispatch->tick();
        self::assertSame('failed', $interrupted->fresh()->status);
        app(SupervisionWorker::class)->handle($interrupted->id, $interrupted->token);
        self::assertSame(1, $executor->calls);
        $transport = $dispatch->manual($s->id, 1, 'operador', (string)Str::uuid());
        (new RunSupervision($transport->id, $old))->failed(new \RuntimeException('Entrega obsoleta'));
        self::assertSame('queued', $transport->fresh()->status);
        (new RunSupervision($transport->id, $transport->token))->failed(new \RuntimeException('Worker detenido'));
        self::assertSame('Worker detenido', $transport->fresh()->error);
        config(['replenishment.supervision_queue_connection' => 'sync']);
        $undelivered = $dispatch->manual($s->id, 1, 'operador', (string)Str::uuid());
        foreach (['12:31','12:47','13:03','13:19'] as $time) {
            CarbonImmutable::setTestNow('2026-11-26 '.$time.' UTC');
            $dispatch->tick();
        }
        self::assertSame(3, $undelivered->fresh()->deliveries);
        self::assertSame(0, $undelivered->fresh()->attempts);
        self::assertSame('failed', $undelivered->fresh()->status);
    }
}
