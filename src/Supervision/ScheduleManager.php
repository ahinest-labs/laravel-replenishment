<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Models\{ProductSupplier,ScheduleVersion,SupervisionSchedule};
use Asisnet\Replenishment\Services\{AdapterRegistry,PersistenceConnection};
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Factory;
use InvalidArgumentException;
use LogicException;

/** Administra el calendario y publica una versión inmutable por modificación. */
final class ScheduleManager
{
    public const TYPES = ['replenishment_needed','missing_presentation','missing_supplier_link'];

    /**
     * @param PersistenceConnection $own Persistencia propia.
     * @param Factory $validation Validación de Laravel.
     * @param AdapterRegistry $sources Catálogo del consumidor para validar selecciones del Evento 3.
     * @param CommercialScope $commercial Alcance comercial del Evento 1.
     */
    public function __construct(private PersistenceConnection $own, private Factory $validation, private CommercialScope $commercial, private AdapterRegistry $sources)
    {
    }

    /**
     * Crea o edita una programación. La edición conserva el estado salvo transición expresa.
     * @param array $input Configuración comercial y calendario.
     * @param string $actor Usuario autenticado.
     * @param int|null $id Identidad a editar.
     * @param int $version Versión observada.
     * @return SupervisionSchedule Cabecera guardada.
     * @throws InvalidArgumentException Ante datos inválidos.
     * @throws LogicException Si otra sesión modificó o archivó el registro.
     */
    public function save(array $input, string $actor, ?int $id = null, int $version = 0): SupervisionSchedule
    {
        $input += ['timezone' => 'America/Caracas','products' => [],'suppliers' => [],'recipients' => [],
            'starts_on' => null,'ends_on' => null,'policy_id' => null,'description' => null,'weekday' => null,'monthday' => null];
        // La versión consultada es inmutable. La cabecera se vuelve a comprobar bajo bloqueo al publicar.
        $previous = $id === null ? [] : ScheduleVersion::query()->useWritePdo()
            ->where('schedule_id', $id)->where('version', $version)->first()?->configuration ?? [];
        if ($id === null && ($input['event_type'] ?? null) === 'replenishment_needed' && is_array($input['planning_options'] ?? [])) {
            $input['planning_options'] = ($input['planning_options'] ?? []) + ['allow_heuristic' => true, 'assume_no_incoming' => true, 'safety_units' => '0'];
        }
        if ($id !== null && ($input['event_type'] ?? null) === 'replenishment_needed' && !array_key_exists('planning_options', $input)) {
            if (isset($previous['planning_options'])) {
                $input['planning_options'] = $previous['planning_options'];
            }
        }
        if (($input['event_type'] ?? null) === 'missing_supplier_link' && !array_key_exists('history_months', $input)) {
            $input['history_months'] = $previous['history_months'] ?? MissingSupplierLink::DEFAULT_HISTORY_MONTHS;
        }
        $rules = [
            'exclusions' => 'sometimes|array|max:20',
            'name' => 'required|string|max:160','description' => 'nullable|string|max:3000',
            'event_type' => 'required|in:'.implode(',', self::TYPES),'frequency' => 'required|in:daily,weekly,monthly',
            'time' => 'required|date_format:H:i','timezone' => 'required|timezone',
            'weekday' => 'nullable|required_if:frequency,weekly|prohibited_unless:frequency,weekly|integer|between:1,7',
            'monthday' => 'nullable|required_if:frequency,monthly|prohibited_unless:frequency,monthly|integer|between:1,31',
            'starts_on' => 'nullable|date_format:Y-m-d','ends_on' => 'nullable|date_format:Y-m-d',
            'scope' => 'required|in:all,selected','products' => 'array|required_if:scope,selected|prohibited_if:scope,all|max:10000',
            'products.*' => 'required|string|max:100|distinct:strict','suppliers' => 'array|max:1000|prohibited_if:event_type,missing_supplier_link',
            'suppliers.*' => 'required|string|max:100|distinct:strict','policy_id' => 'nullable|integer|min:1|prohibited_unless:event_type,replenishment_needed',
            'history_months' => 'sometimes|required|prohibited_unless:event_type,missing_supplier_link|integer|between:6,12',
            'planning_options' => 'sometimes|array:allow_heuristic,assume_no_incoming,safety_units,safety_unit|prohibited_unless:event_type,replenishment_needed',
            'planning_options.allow_heuristic' => 'sometimes|boolean',
            'planning_options.assume_no_incoming' => 'sometimes|boolean',
            'planning_options.safety_units' => ['nullable','string','regex:/^\d{1,18}(?:\.\d{1,12})?$/D'],
            'planning_options.safety_unit' => 'nullable|string|max:100',
            'recipients' => 'required|array|min:1|max:100','recipients.*' => 'required|string|email:rfc|max:254|distinct:ignore_case',
        ];
        $validator = $this->validation->make($input, $rules);
        if ($validator->fails()) {
            throw new InvalidArgumentException('Revise los campos de la programación: '.implode(', ', array_keys($validator->failed())).'.');
        }
        $config = $validator->validated();
        $priorRules = $previous['exclusions'] ?? [];
        $config['exclusions'] = array_key_exists('exclusions', $config)
            ? ProductExclusions::validate($config['exclusions'], $priorRules, config('replenishment.supervision_allow_product_comparison') === true)
            : $priorRules;
        if (isset($config['history_months'])) {
            $config['history_months'] = (int)$config['history_months'];
        }
        foreach (['products','suppliers','recipients'] as $key) {
            $config[$key] = array_values($config[$key] ?? []);
        }
        foreach (['weekday','monthday','policy_id'] as $key) {
            $config[$key] = isset($config[$key]) ? (int)$config[$key] : null;
        }
        foreach (['allow_heuristic', 'assume_no_incoming'] as $flag) {
            if (isset($config['planning_options'][$flag])) {
                $config['planning_options'][$flag] = (bool)$config['planning_options'][$flag];
            }
        }
        if ($config['event_type'] === 'replenishment_needed') {
            $config['suppliers'] = [$this->commercial->validate($config)];
        }
        if ($config['event_type'] === 'missing_presentation') {
            $links = ProductSupplier::activeForSuppliers($config['suppliers']);
            if ($config['suppliers'] && array_diff($config['suppliers'], (clone $links)->distinct()->pluck('supplier_id')->all())) {
                throw new InvalidArgumentException('Seleccione proveedores con vínculos activos.');
            }
            foreach (array_chunk($config['products'], 300) as $codes) {
                if (array_diff($codes, (clone $links)->whereIn('product_id', $codes)->distinct()->pluck('product_id')->all())) {
                    throw new InvalidArgumentException('La selección contiene productos sin vínculos activos en este ámbito.');
                }
            }
        }
        if ($config['event_type'] === 'missing_supplier_link' && $config['scope'] === 'selected') {
            $missing = array_fill_keys($config['products'], true);
            foreach ($this->sources->resolve('supplier_evidence')->codePages($config['products']) as $page) {
                foreach ($page as $code) {
                    unset($missing[$code]);
                }
            }
            if ($missing) {
                throw new InvalidArgumentException('La selección contiene códigos ausentes del maestro de productos.');
            }
        }
        if ($config['starts_on'] && $config['ends_on'] && $config['starts_on'] > $config['ends_on']) {
            throw new InvalidArgumentException('El vencimiento debe ser igual o posterior al inicio.');
        }
        return $this->own->transaction(function () use ($id, $version, $actor, $config) {
            $schedule = $id === null ? new SupervisionSchedule(['created_by' => $actor,'status' => 'paused','version' => 0]) : $this->locked($id, $version);
            return $this->publish($schedule, $config, $actor);
        });
    }

    /**
     * Activa, pausa o archiva sin borrar ejecuciones ni versiones.
     * @param int $id Programación.
     * @param int $version Versión presentada.
     * @param string $status Destino.
     * @param string $actor Operador.
     * @return SupervisionSchedule Cabecera actualizada.
     * @throws LogicException Ante una edición concurrente.
     * @throws InvalidArgumentException Ante estado inválido.
     */
    public function transition(int $id, int $version, string $status, string $actor): SupervisionSchedule
    {
        if (!in_array($status, ['active','paused','archived'], true)) {
            throw new InvalidArgumentException('Estado inválido.');
        }
        return $this->own->transaction(function () use ($id, $version, $status, $actor) {
            $schedule = $this->locked($id, $version);
            if ($schedule->status === $status) {
                return $schedule;
            }
            $schedule->status = $status;
            return $this->publish($schedule, $this->configuration($schedule), $actor);
        });
    }

    /**
     * Recupera la configuración vigente desde la versión de la cabecera.
     * @param SupervisionSchedule $schedule Cabecera.
     * @return array Fotografía completa.
     */
    public function configuration(SupervisionSchedule $schedule): array
    {
        $config = ScheduleVersion::where('schedule_id', $schedule->id)->where('version', $schedule->version)->firstOrFail()->configuration;
        if ($config['event_type'] === 'missing_supplier_link') {
            $config['history_months'] ??= MissingSupplierLink::DEFAULT_HISTORY_MONTHS;
        }
        $config['exclusions'] ??= [];
        return $config;
    }

    /**
     * Adquiere la cabecera para una edición optimista.
     * @param int $id Identidad.
     * @param int $version Versión esperada.
     * @return SupervisionSchedule Cabecera bloqueada.
     * @throws LogicException Si quedó obsoleta.
     */
    private function locked(int $id, int $version): SupervisionSchedule
    {
        $schedule = SupervisionSchedule::lockForUpdate()->findOrFail($id);
        if ($schedule->version !== $version || $schedule->status === 'archived') {
            throw new LogicException('Recargue la programación antes de modificarla.');
        }
        return $schedule;
    }

    /**
     * Guarda cabecera y revisión dentro de la misma transacción propia.
     * @param SupervisionSchedule $schedule Cabecera bloqueada o nueva.
     * @param array $config Datos validados.
     * @param string $actor Autor.
     * @return SupervisionSchedule Cabecera confirmada.
     */
    private function publish(SupervisionSchedule $schedule, array $config, string $actor): SupervisionSchedule
    {
        if (trim($actor) === '' || mb_strlen($actor) > 100) {
            throw new InvalidArgumentException('Se requiere un operador identificado.');
        }
        $config['status'] = $schedule->status;
        $schedule->fill(['name' => $config['name'],'event_type' => $config['event_type'],'version' => $schedule->version + 1,
            'missing_recorded' => false,'next_due' => $schedule->status === 'active' ? ScheduleCalendar::next($config, CarbonImmutable::now()->timestamp) : null]);
        $schedule->save();
        ScheduleVersion::create(['schedule_id' => $schedule->id,'version' => $schedule->version,'actor_id' => $actor,'configuration' => $config]);
        return $schedule;
    }
}
