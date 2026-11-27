<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Contracts;

/** Lee identidades y descripciones observadas en el maestro para una selección acotada. */
interface ProductDescriptionSource
{
    /** @param string[] $codes Identidades exactas, preservando ceros iniciales.
     * @return array Mapa de código a descripción textual o NULL si falta la descripción.
     * @throws \Throwable Si la consulta no se puede completar. */
    public function descriptions(array $codes): array;
}
