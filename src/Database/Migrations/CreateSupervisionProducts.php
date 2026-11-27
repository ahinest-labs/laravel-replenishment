<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Database\Migrations;

use Asisnet\Replenishment\Services\PersistenceConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\{Blueprint, Builder};

/** Añade el avance reanudable y la evidencia individual a las ejecuciones de supervisión. */
final class CreateSupervisionProducts extends Migration
{
    /** Obtiene el esquema dedicado. @return Builder Esquema propio. @throws \LogicException Fuera del migrador autorizado. */
    private function schema(): Builder
    {
        $own = app(PersistenceConnection::class);
        if (!$own->isMigrating()) {
            throw new \LogicException('Use el migrador de Replenishment.');
        }
        return $own->connection()->getSchemaBuilder();
    }

    /** Añade un cursor opcional sin reinterpretar ejecuciones históricas. @return void */
    public function up(): void
    {
        $schema = $this->schema();
        $schema->table('replenishment_supervision_runs', function (Blueprint $table) {
            $table->longText('checkpoint')->nullable();
        });
        $schema->create('replenishment_supervision_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->string('product_id', 100);
            $table->string('classification', 32);
            $table->longText('evidence');
            $table->timestamps(6);
            $table->unique(['run_id', 'product_id'], 'rep_supervised_product');
            $table->index(['run_id', 'classification'], 'rep_supervised_class');
            $table->foreign('run_id', 'rep_supervised_run')->references('id')->on('replenishment_supervision_runs')->onDelete('no action');
        });
    }

    /** Revierte exclusivamente los datos específicos del procesamiento por producto. @return void */
    public function down(): void
    {
        $schema = $this->schema();
        $schema->drop('replenishment_supervision_products');
        $schema->table('replenishment_supervision_runs', fn (Blueprint $table) => $table->dropColumn('checkpoint'));
    }
}
