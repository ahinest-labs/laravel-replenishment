<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Models;

/** Ejecución individual ligada a una versión exacta y una ocurrencia única. */
final class SupervisionRun extends ReplenishmentModel
{
    protected $table = 'replenishment_supervision_runs';
    protected $fillable = ['mail_requested','schedule_id','version','origin','occurrence','requested_by','status','planned_at','started_at','finished_at','duration_ms','deliveries','attempts','token','lease_until','error','checkpoint','errors','results','counts'];
    protected $casts = ['mail_requested'=>'boolean','version' => 'integer','planned_at' => 'integer','started_at' => 'integer','finished_at' => 'integer','duration_ms' => 'integer','deliveries' => 'integer','attempts' => 'integer','lease_until' => 'integer','checkpoint' => 'array','errors' => 'array','results' => 'array','counts' => 'array'];
    protected array $fixedFields = ['mail_requested','schedule_id','version','origin','occurrence','requested_by','planned_at'];
    protected $hidden = ['token', 'checkpoint'];
    /**
     * Añade la causa a la bitácora bajo el bloqueo de la ejecución, incluso si una entrega posterior tiene éxito.
     * @param string $stage Etapa técnica.
     * @param string $message Descripción del fallo.
     * @return void
     */
    public function recordError(string $stage, string $message): void
    {
        $this->error = mb_substr($message, 0, 1000);
        $entries = $this->errors ?? [];
        $entries[] = ['at' => \Carbon\CarbonImmutable::now()->timestamp,'stage' => $stage,'delivery' => $this->deliveries,
            'attempt' => $this->attempts,'message' => $this->error];
        $this->errors = $entries;
    }

    /**
     * Conserva todo intento incluso después de archivar su programación.
     * @return void
     */
    protected static function booted(): void
    {
        parent::booted();
        static::deleting(static fn () => throw new \LogicException('El historial de supervisión debe conservarse.'));
    }

    /**
     * Protege los resultados terminales contra reescrituras.
     * @return void
     * @throws \LogicException Ante una modificación histórica.
     */
    protected function validatePersistence(): void
    {
        parent::validatePersistence();
        if ($this->exists && !in_array($this->getRawOriginal('status'), ['queued','running'], true) && $this->isDirty()) {
            throw new \LogicException('Una ejecución de supervisión finalizada es inmutable.');
        }
    }
}
