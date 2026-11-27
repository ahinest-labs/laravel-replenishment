<?php

declare(strict_types=1);

namespace Asisnet\Replenishment\Supervision;

use Asisnet\Replenishment\Services\{AdapterRegistry,GenerationFailure};
use InvalidArgumentException;

/** Valida reglas declarativas y contrasta el maestro por bloques antes de autorizar el análisis. */
final class ProductExclusions
{
    public const PAGE_SIZE = 10;

    /** @param AdapterRegistry $sources Directorio de fuentes de lectura del consumidor. */
    public function __construct(private AdapterRegistry $sources) {}

    /** Comprueba la estructura exacta y los límites al publicar una versión.
     * @param mixed $rules Lista propuesta. @param array $previous Reglas de la versión observada.
     * @param bool $comparisons Habilitación de nuevas comparaciones textuales.
     * @return array Reglas admitidas, sin convertir ni recortar códigos.
     * @throws InvalidArgumentException Si una regla no puede publicarse. */
    public static function validate(mixed $rules, array $previous, bool $comparisons): array
    {
        if (!is_array($rules) || !array_is_list($rules) || count($rules) > 20) {
            throw new InvalidArgumentException('Indique una lista de hasta 20 reglas de exclusión.');
        }
        foreach ($rules as $index => $rule) {
            $field = $rule['field'] ?? null;
            $operator = $rule['operator'] ?? null;
            $message = 'Revise la regla de exclusión '.($index + 1).'.';
            if (!is_array($rule) || !in_array($field, ['producto','descripcio'], true)
                || !in_array($operator, ['=','IN','LIKE','>','<'], true)) {
                throw new InvalidArgumentException($message);
            }
            if (in_array($operator, ['>','<'], true)) {
                // Una regla ya publicada puede conservarse o retirarse aun con la opción deshabilitada.
                $existing = false;
                foreach ($previous as $key => $old) {
                    if ($old['field'] === $field && $old['operator'] === $operator && $old['value'] === ($rule['value'] ?? null)) {
                        $existing = $key;
                        break;
                    }
                }
                if ($field !== 'producto' || (!$comparisons && $existing === false)) {
                    throw new InvalidArgumentException('La comparación textual de código no está habilitada para esta regla.');
                }
                if ($existing !== false) {
                    unset($previous[$existing]);
                }
            }
            $key = $operator === 'IN' ? 'values' : 'value';
            if (count($rule) !== 3 || !array_key_exists($key, $rule)) {
                throw new InvalidArgumentException($message);
            }
            $values = $operator === 'IN' ? $rule[$key] : [$rule[$key]];
            if (!is_array($values) || !array_is_list($values) || !$values || count($values) > 100) {
                throw new InvalidArgumentException($message.' IN requiere entre 1 y 100 valores.');
            }
            foreach ($values as $value) {
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || trim($value) === ''
                    || mb_strlen($value, 'UTF-8') > 200 || preg_match('/\p{Cc}/u', $value)) {
                    throw new InvalidArgumentException($message.' Use texto de 1 a 200 caracteres sin controles.');
                }
            }
        }
        return $rules;
    }

    /** Examina candidatos del ámbito y conserva el resto del bloque junto al cursor confirmado.
     * @param array $config Reglas de la versión. @param array $checkpoint Avance original del detector.
     * @param string $code Producto actual. @param array $page Candidatos ordenados desde el producto actual.
     * @param callable $observe Analiza el producto y puede precargar únicamente los códigos autorizados.
     * @param array $onExcluded Continuación específica para saltar el análisis.
     * @return array|null Resultado individual o ausencia si desapareció el candidato del ámbito.
     * @throws \Throwable Si una lectura requerida no está disponible; se conserva el cursor. */
    public function screen(array $config, array $checkpoint, string $code, array $page, callable $observe, array $onExcluded = []): ?array
    {
        $rules = $config['exclusions'] ?? [];
        if (!$rules) {
            return $observe($page);
        }
        $batch = $checkpoint['continuation']['exclusion_batch'] ?? [];
        if (!array_key_exists($code, $batch)) {
            $names = $this->sources->resolve('product_descriptions')->descriptions($page);
            $batch = [];
            foreach ($page as $id) {
                if (!array_key_exists($id, $names)) {
                    throw new GenerationFailure('product_missing', 'Falta el producto '.$id.' en la lectura del maestro para exclusiones.', true);
                }
                $matches = $this->matches($rules, $id, $names[$id]);
                $batch[$id] = $matches ? ['product_name'=>$names[$id], 'matches'=>$matches] : null;
            }
        }
        $match = $batch[$code];
        if ($match === null) {
            $allowed = array_values(array_filter($page, fn ($id) => array_key_exists($id, $batch) && $batch[$id] === null));
            $item = $observe($allowed);
        } else {
            $item = ['product_id'=>$code, 'classification'=>'excluded', 'evidence'=>['product_id'=>$code,
                'product_name'=>$match['product_name'], 'matched_rules'=>array_values(array_intersect_key($rules, array_flip($match['matches'])))],
                'continuation'=>$onExcluded];
        }
        if ($item !== null) {
            unset($batch[$code]);
            $item['continuation']['exclusion_batch'] = $batch;
        }
        return $item;
    }

    /** Evalúa todas las reglas para conservar cada coincidencia. Las cadenas se comparan en UTF-8 minúscula.
     * @param array $rules Reglas validadas. @param string $code Identidad del maestro. @param string|null $name Descripción observada.
     * @return int[] Posiciones coincidentes. @throws GenerationFailure Si falta una descripción necesaria. */
    private function matches(array $rules, string $code, ?string $name): array
    {
        $matches = [];
        foreach ($rules as $i => $rule) {
            $subject = $rule['field'] === 'producto' ? $code : $name;
            if ($subject === null || trim($subject) === '') {
                throw new GenerationFailure('description_missing', 'Falta la descripción del producto '.$code.' para evaluar sus exclusiones.', true);
            }
            $subject = mb_strtolower($subject, 'UTF-8');
            foreach ($rule['values'] ?? [$rule['value']] as $value) {
                $value = mb_strtolower($value, 'UTF-8');
                $matched = match ($rule['operator']) {
                    '=', 'IN' => $subject === $value,
                    '>' => strcmp($subject, $value) > 0,
                    '<' => strcmp($subject, $value) < 0,
                    'LIKE' => $this->like($subject, $value),
                };
                if ($matched) {
                    $matches[] = $i;
                    break;
                }
            }
        }
        return $matches;
    }

    /** Compara caracteres Unicode; % consume cualquier secuencia y _ un carácter. El resto es literal.
     * @param string $subject Texto observado en minúscula. @param string $pattern Patrón en minúscula.
     * @return bool Coincidencia del texto completo. */
    private function like(string $subject, string $pattern): bool
    {
        $chars = mb_str_split($subject, 1, 'UTF-8');
        $tokens = mb_str_split($pattern, 1, 'UTF-8');
        $i = $j = $resume = 0;
        $star = null;
        while ($i < count($chars)) {
            $token = $tokens[$j] ?? null;
            if ($token === '%') {
                $star = ++$j;
                $resume = $i;
            } elseif ($token === '_' || $token === $chars[$i]) {
                $i++;
                $j++;
            } elseif ($star !== null) {
                $j = $star;
                $i = ++$resume;
            } else {
                return false;
            }
        }
        while (($tokens[$j] ?? null) === '%') {
            $j++;
        }
        return $j === count($tokens);
    }
}
