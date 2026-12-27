<?php

namespace App\Services\Connect;

class ConnectPermissions
{
    /**
     * @param  array<string, mixed>  $input
     * @return array{databases: list<string>, folders: list<string>, share_env: bool}
     */
    public static function normalize(array $input): array
    {
        $clean = static function (mixed $values): array {
            $items = [];

            foreach ((array) $values as $value) {
                if (! is_string($value)) {
                    continue;
                }

                $value = trim($value);

                if ($value !== '') {
                    $items[] = $value;
                }
            }

            $items = array_values(array_unique($items));
            sort($items, SORT_STRING);

            return $items;
        };

        return [
            'databases' => $clean($input['databases'] ?? []),
            'folders' => $clean($input['folders'] ?? []),
            'share_env' => (bool) ($input['share_env'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $permissions
     */
    public static function hasAny(array $permissions): bool
    {
        $normalized = self::normalize($permissions);

        return $normalized['databases'] !== []
            || $normalized['folders'] !== []
            || $normalized['share_env'];
    }

    /**
     * @param  array<string, mixed>  $permissions
     */
    public static function hash(array $permissions): string
    {
        return hash('sha256', (string) json_encode(self::normalize($permissions)));
    }

    /**
     * @param  array<string, mixed>|null  $left
     * @param  array<string, mixed>|null  $right
     */
    public static function equal(?array $left, ?array $right): bool
    {
        return $left !== null
            && $right !== null
            && self::hash($left) === self::hash($right);
    }
}
