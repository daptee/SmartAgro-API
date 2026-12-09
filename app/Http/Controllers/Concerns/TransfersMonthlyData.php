<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Classification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Lógica compartida del export/import mensual entre ambientes (dev <-> prod).
 *
 * Los esquemas y los catálogos (clasificaciones, segmentos, etc.) de cada ambiente
 * pueden diferir, por lo que al importar:
 *  - se descartan columnas que no existen en la tabla destino,
 *  - se reasignan las clasificaciones por nombre (los IDs no coinciden entre ambientes),
 *  - se anulan las foreign keys que apuntan a registros inexistentes en destino.
 */
trait TransfersMonthlyData
{
    /** Mapa id_classification del archivo => id_classification del ambiente destino (null = sin equivalente). */
    private array $classificationMap = [];

    /**
     * Arma la sección "references" del export con los datos necesarios para
     * reasignar IDs de catálogos en el ambiente destino.
     */
    private function buildReferences(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $records) {
            foreach ($records as $record) {
                if (!empty($record['id_classification'])) {
                    $ids[(int) $record['id_classification']] = true;
                }
            }
        }

        if (empty($ids)) {
            return ['classifications' => []];
        }

        $classifications = Classification::withTrashed()
            ->with(['parent' => fn($q) => $q->withTrashed()])
            ->whereIn('id', array_keys($ids))
            ->get()
            ->mapWithKeys(fn($c) => [$c->id => [
                'name'        => $c->name,
                'short_name'  => $c->short_name,
                'parent_name' => $c->parent?->name,
            ]])
            ->all();

        return ['classifications' => $classifications];
    }

    /**
     * Construye el mapa de clasificaciones origen => destino usando nombre (+ nombre del padre).
     * Si el archivo no trae referencias (exports viejos) el mapa queda vacío y el
     * control de foreign keys se encarga de los IDs inexistentes.
     */
    private function loadClassificationMap(array $references): void
    {
        $this->classificationMap = [];
        $source = $references['classifications'] ?? [];
        if (empty($source)) {
            return;
        }

        $target = Classification::with('parent')->get();
        $norm   = fn($v) => mb_strtolower(trim((string) $v));

        foreach ($source as $oldId => $ref) {
            $byName = $target->filter(fn($c) => $norm($c->name) === $norm($ref['name'] ?? ''));

            // Desempatar por clasificación padre cuando hay nombres repetidos
            if ($byName->count() > 1 && isset($ref['parent_name'])) {
                $byParent = $byName->filter(fn($c) => $norm($c->parent?->name) === $norm($ref['parent_name']));
                if ($byParent->isNotEmpty()) {
                    $byName = $byParent;
                }
            }

            $this->classificationMap[(int) $oldId] = $byName->count() === 1 ? $byName->first()->id : null;
        }
    }

    /**
     * Importa un bloque de registros para el mes/año.
     * - Sin overwrite: solo inserta si no existen datos para el mes/año en la tabla.
     * - Con overwrite: elimina (soft delete) los datos existentes del mes/año y luego inserta.
     *
     * @param callable $scope Recibe la clase del modelo y devuelve el query filtrado por mes/año.
     */
    private function importBlock(string $key, array $records, string $model, callable $scope, string $now, bool $overwrite = false): string
    {
        if (empty($records)) {
            return 'skipped (no data in file)';
        }

        $removed = 0;
        if ($scope($model)->exists()) {
            if (!$overwrite) {
                return 'skipped (already exists)';
            }
            $removed = $scope($model)->delete();
        }

        $instance   = new $model;
        $connection = $instance->getConnectionName();
        $table      = $instance->getTable();
        $columns    = array_flip(Schema::connection($connection)->getColumnListing($table));
        $notes      = [];

        // Limpiar campos autogenerados, descartar columnas inexistentes y preparar para inserción masiva
        $ignored   = [];
        $unmatched = [];
        $toInsert  = array_map(function ($record) use ($now, $columns, &$ignored, &$unmatched) {
            unset($record['id']);

            // Convertimos el formato ISO (con T y Z) al formato estándar de MySQL
            $record['created_at'] = !empty($record['created_at'])
                ? date('Y-m-d H:i:s', strtotime($record['created_at']))
                : $now;
            $record['updated_at'] = $now;

            // Reasignar clasificación al ID equivalente del ambiente destino
            if (!empty($record['id_classification']) && array_key_exists((int) $record['id_classification'], $this->classificationMap)) {
                $oldId = (int) $record['id_classification'];
                $record['id_classification'] = $this->classificationMap[$oldId];
                if ($record['id_classification'] === null) {
                    $unmatched[$oldId] = true;
                }
            }

            foreach ($record as $k => $v) {
                if (!isset($columns[$k])) {
                    $ignored[$k] = true;
                    unset($record[$k]);
                } elseif (is_array($v)) {
                    $record[$k] = json_encode($v);
                }
            }
            return $record;
        }, $records);

        if (!empty($ignored)) {
            $notes[] = 'ignored columns: ' . implode(', ', array_keys($ignored));
        }
        if (!empty($unmatched)) {
            $notes[] = 'id_classification without match by name, set to null: ' . implode(', ', array_keys($unmatched));
        }

        $toInsert = $this->nullifyMissingForeignKeys($toInsert, $connection, $table, $notes);

        $model::insert($toInsert);

        $result = $removed > 0
            ? 'replaced (' . count($toInsert) . ' records imported, ' . $removed . ' removed)'
            : 'imported (' . count($toInsert) . ' records)';

        return empty($notes) ? $result : $result . ' [' . implode('; ', $notes) . ']';
    }

    /**
     * Revisa las foreign keys reales de la tabla destino. Los valores que apuntan a
     * registros inexistentes se ponen en null si la columna lo permite; si no, se
     * lanza un error descriptivo en lugar del error SQL genérico.
     */
    private function nullifyMissingForeignKeys(array $records, ?string $connection, string $table, array &$notes): array
    {
        $db  = DB::connection($connection);
        $fks = $db->select(
            'SELECT k.COLUMN_NAME AS col, k.REFERENCED_TABLE_NAME AS ref_table, k.REFERENCED_COLUMN_NAME AS ref_col, c.IS_NULLABLE AS nullable
               FROM information_schema.KEY_COLUMN_USAGE k
               JOIN information_schema.COLUMNS c
                 ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
              WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL',
            [$table]
        );

        foreach ($fks as $fk) {
            $values = array_unique(array_filter(
                array_column($records, $fk->col),
                fn($v) => $v !== null && $v !== ''
            ));
            if (empty($values)) {
                continue;
            }

            $existing = $db->table($fk->ref_table)->whereIn($fk->ref_col, $values)->pluck($fk->ref_col)->map(fn($v) => (string) $v)->all();
            $missing  = array_values(array_diff(array_map('strval', $values), $existing));
            if (empty($missing)) {
                continue;
            }

            if ($fk->nullable !== 'YES') {
                throw new RuntimeException(
                    "La tabla {$table}: {$fk->col} referencia IDs que no existen en {$fk->ref_table} (" . implode(', ', $missing) . ') y la columna no admite null.'
                );
            }

            $missingSet = array_flip($missing);
            foreach ($records as &$record) {
                if (isset($record[$fk->col]) && isset($missingSet[(string) $record[$fk->col]])) {
                    $record[$fk->col] = null;
                }
            }
            unset($record);

            $notes[] = "{$fk->col} set to null (not found in {$fk->ref_table}: " . implode(', ', $missing) . ')';
        }

        return $records;
    }
}
