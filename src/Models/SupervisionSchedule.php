<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Models;

/** Cabecera de programación con la próxima ocurrencia en segundos UTC. */
final class SupervisionSchedule extends ReplenishmentModel
{
    protected $table = 'replenishment_schedules';
    protected $fillable = ['name','event_type','status','version','created_by','next_due','missing_recorded'];
    protected $casts = ['version' => 'integer','next_due' => 'integer','missing_recorded' => 'boolean'];
    protected array $fixedFields = ['created_by'];
}
