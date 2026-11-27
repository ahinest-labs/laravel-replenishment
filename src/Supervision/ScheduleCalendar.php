<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use DateTimeImmutable;
use DateTimeZone;

/** Convierte ocurrencias civiles del calendario configurado a instantes UTC. */
final class ScheduleCalendar
{
    /**
     * Busca desde el instante indicado, inclusive. Omite fechas y horas civiles inexistentes.
     * @param array $config Calendario validado, con límites civiles inclusivos.
     * @param int $from Primer segundo UTC admisible.
     * @return int|null Siguiente instante, o null tras el vencimiento.
     */
    public static function next(array $config, int $from): ?int
    {
        $zone = new DateTimeZone($config['timezone']);
        $today = (new DateTimeImmutable('@'.$from))->setTimezone($zone)->format('Y-m-d');
        $date = max($today, $config['starts_on'] ?? $today);
        $day = new DateTimeImmutable($date.' 12:00:00', $zone);
        while (true) {
            $date = $day->format('Y-m-d');
            if (isset($config['ends_on']) && $date > $config['ends_on']) {
                return null;
            }
            $matches = match ($config['frequency']) {
                'weekly' => (int)$day->format('N') === $config['weekday'],
                'monthly' => (int)$day->format('j') === $config['monthday'],
                default => true,
            };
            if ($matches) {
                $wall = $date.' '.$config['time'];
                $instant = new DateTimeImmutable($wall, $zone);
                if ($instant->format('Y-m-d H:i') === $wall && $instant->getTimestamp() >= $from) {
                    return $instant->getTimestamp();
                }
            }
            $day = $day->modify('+1 day');
        }
    }
}
