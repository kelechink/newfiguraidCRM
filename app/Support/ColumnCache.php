<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Eloquent asks MySQL for a table's column list (information_schema) the first time a model is filled in
 * each request, for every model that uses $guarded. On the shared host that query is slow and builds
 * on-disk temp tables; when the server's /tmp is full the query fails and the page shows a 500 (often at
 * sign-in). This loads every table's columns with ONE query, keeps the map in a local file until the
 * migrations change, and hands it to Eloquent so no request needs information_schema.
 */
class ColumnCache
{
    public static function prime(): void
    {
        try {
            $map = self::map();
        } catch (\Throwable) {
            return; // Eloquent falls back to its own lookup
        }
        if ($map) {
            self::install($map);
        }
    }

    /** @param array<string, list<string>> $map table => columns */
    public static function install(array $map): void
    {
        \Closure::bind(function () use ($map) {
            static::$guardableColumns = new class($map) implements \ArrayAccess {
                private array $byClass = [];

                public function __construct(private array $tables) {}

                public function offsetExists(mixed $class): bool
                {
                    return $this->resolve($class) !== null;
                }

                public function offsetGet(mixed $class): mixed
                {
                    return $this->resolve($class);
                }

                public function offsetSet(mixed $class, mixed $cols): void
                {
                    $this->byClass[$class] = $cols;
                }

                public function offsetUnset(mixed $class): void
                {
                    unset($this->byClass[$class]);
                }

                private function resolve(string $class): ?array
                {
                    if (! array_key_exists($class, $this->byClass)) {
                        $table = class_exists($class) ? (new $class)->getTable() : null;
                        $this->byClass[$class] = $table ? ($this->tables[$table] ?? null) : null;
                    }

                    return $this->byClass[$class];
                }
            };
        }, null, Model::class)();
    }

    private static function map(): ?array
    {
        if (DB::getDriverName() !== 'mysql') {
            return null;
        }
        // Keyed on the migrations actually applied (a cheap count), so a deploy that adds columns rebuilds it.
        $applied = DB::table('migrations')->count().'-'.DB::table('migrations')->max('id');
        $file = storage_path('framework/cache/columns-'.md5(DB::getDatabaseName().'|'.$applied).'.php');
        if (is_file($file)) {
            return require $file;
        }
        $map = [];
        foreach (DB::select('select table_name as t, column_name as c from information_schema.columns where table_schema = database() order by table_name, ordinal_position') as $r) {
            $map[$r->t][] = $r->c;
        }
        if ($map) {
            foreach (glob(storage_path('framework/cache/columns-*.php')) ?: [] as $old) {
                @unlink($old);
            }
            @file_put_contents($file.'.tmp', '<?php return '.var_export($map, true).';');
            @rename($file.'.tmp', $file);
        }

        return $map;
    }
}
