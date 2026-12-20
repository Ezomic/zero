<?php

declare(strict_types=1);

namespace App\Database;

use App\Support\StorableText;
use Illuminate\Database\PostgresConnection as BasePostgresConnection;

/**
 * Cleans every string bound to a query before PostgreSQL sees it (ZERO-149).
 *
 * A string with invalid UTF-8 or a NUL byte is one PostgreSQL would reject
 * outright, so cleaning it changes nothing that would otherwise have worked.
 * Doing it here rather than per model covers every write the sync makes,
 * raw query builder updates included, and lookups too: a message id with a
 * bad byte in it is looked up the same way it was stored, so it still finds
 * its row.
 *
 * Laravel already base64-encodes the cache and session values that carry
 * NUL bytes on PostgreSQL, so nothing it relies on passes through here
 * altered.
 */
class PostgresConnection extends BasePostgresConnection
{
    /**
     * @param  array<array-key, mixed>  $bindings
     * @return array<array-key, mixed>
     */
    public function prepareBindings(array $bindings)
    {
        $bindings = parent::prepareBindings($bindings);

        foreach ($bindings as $key => $value) {
            if (is_string($value)) {
                $bindings[$key] = StorableText::clean($value);
            }
        }

        return $bindings;
    }
}
