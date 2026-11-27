<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Models;

/** Resultado inmutable de una observación confirmada, identificado por ejecución y producto. */
final class SupervisionProduct extends ReplenishmentModel
{
    protected $table = 'replenishment_supervision_products';
    protected $fillable = ['run_id', 'product_id', 'classification', 'evidence'];
    protected $casts = ['evidence' => 'array'];
    protected array $requiredFields = ['run_id', 'product_id', 'classification', 'evidence'];
    protected array $externalIds = ['product_id'];
    protected bool $historical = true;
}
