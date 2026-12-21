<?php

namespace App\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * An array kept as JSON that only counts as changed when its content is. MySQL gives a JSON object back with its keys in
 * an order of its own, so the plain `array` cast takes an untouched value for a change: a needless audit row, and on a
 * released offer a refused save (GuardsLifecycleAttributes).
 *
 * @implements CastsAttributes<array<mixed>|null, array<mixed>|null>
 */
class StoredJson implements CastsAttributes, ComparesCastableAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $value === null ? null : (array) json_decode((string) $value, true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return self::same($firstValue === null ? null : json_decode((string) $firstValue, true), $secondValue === null ? null : json_decode((string) $secondValue, true));
    }

    /**
     * Whether two decoded values say the same, whatever the order of their keys. Lists keep their order.
     */
    public static function same(mixed $first, mixed $second): bool
    {
        if (! is_array($first) || ! is_array($second)) {
            return $first === $second || (is_numeric($first) && is_numeric($second) && (float) $first === (float) $second);
        }

        return count($first) === count($second)
            && array_all($first, fn (mixed $value, int|string $key): bool => array_key_exists($key, $second) && self::same($value, $second[$key]));
    }
}
