<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Models;

/** Intento lógico de entrega, independiente de la ejecución comercial y exclusivo por destinatario. */
final class SupervisionNotice extends ReplenishmentModel
{
    protected $table = 'replenishment_supervision_notices';
    protected $fillable = ['run_id','version','recipient','status','attempts','requested_at','available_at','token','transport_at','accepted_at','last_error'];
    protected array $fixedFields = ['run_id','version','recipient','requested_at'];
    protected $casts = ['version'=>'integer','attempts'=>'integer','available_at'=>'integer','requested_at'=>'integer','transport_at'=>'integer','accepted_at'=>'integer'];
    protected array $allowedValues = ['status'=>['pending','sending','sent','failed','uncertain']];
    protected $hidden = ['token'];
}
