<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Stores a setting's value as JSON, so its type (string, int, float, bool, array) survives the round trip,
 * encrypted with the application key when the model's "is_encrypted" attribute is true.
 *
 * @implements CastsAttributes<mixed, mixed>
 */
class SettingValue implements CastsAttributes
{
    /**
     * Cast the given value.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return self::decode($value, (bool) ($attributes['is_encrypted'] ?? false));
    }

    /**
     * Prepare the given value for storage.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::encode($value, (bool) ($attributes['is_encrypted'] ?? false));
    }

    /**
     * Turn a value into its stored form; null stays null.
     */
    public static function encode(mixed $value, bool $isEncrypted): ?string
    {
        if (is_null($value)) {
            return null;
        }

        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return $isEncrypted ? Crypt::encryptString($json) : $json;
    }

    /**
     * Turn a stored value back into the value it was made from.
     */
    public static function decode(?string $storedValue, bool $isEncrypted): mixed
    {
        if (is_null($storedValue)) {
            return null;
        }

        $json = $isEncrypted ? Crypt::decryptString($storedValue) : $storedValue;

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
