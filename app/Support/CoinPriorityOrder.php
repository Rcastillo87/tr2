<?php

namespace App\Support;

/**
 * p163 (dueño 19-dic, D-98): orden de Trading › Cuentas (suscripciones y modal «Agregar configuración»): primero por
 * moneda (A → Z) y, dentro de la moneda, primero la preferida para Real (★, D-85). Un grupo de varias monedas se ordena
 * por la primera en orden alfabético y es «preferido» si lo es en esa moneda. Empate: por id (orden estable).
 * Puro para poder probarlo.
 */
final class CoinPriorityOrder
{
    /**
     * @param  array{symbols: string[], preferred: string[], id: int}  $a  preferred = monedas donde el grupo es la ★
     * @param  array{symbols: string[], preferred: string[], id: int}  $b
     */
    public static function compare(array $a, array $b): int
    {
        [$coinA, $prefA] = self::key($a);
        [$coinB, $prefB] = self::key($b);

        return strcmp($coinA, $coinB) ?: ($prefB <=> $prefA) ?: ((int) $a['id'] <=> (int) $b['id']);
    }

    /** @return array{0: string, 1: bool} primera moneda (A → Z) y si el grupo es la ★ de esa moneda */
    public static function key(array $g): array
    {
        $symbols = array_values(array_filter(array_map('strval', (array) ($g['symbols'] ?? [])), fn ($s) => $s !== ''));
        sort($symbols, SORT_STRING);
        $first = $symbols[0] ?? '';

        return [$first, $first !== '' && in_array($first, array_map('strval', (array) ($g['preferred'] ?? [])), true)];
    }
}
