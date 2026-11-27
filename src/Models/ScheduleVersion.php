<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Models;

/** Fotografía inmutable de configuración y autor de cada modificación. */
final class ScheduleVersion extends ReplenishmentModel
{
    protected $table = 'replenishment_schedule_versions';
    protected $fillable = ['schedule_id','version','configuration','actor_id'];
    protected $casts = ['version' => 'integer','configuration' => 'array'];
    protected bool $historical = true;
}
