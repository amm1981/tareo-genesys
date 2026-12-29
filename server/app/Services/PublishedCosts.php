<?php

namespace App\Services;

use App\Exceptions\SyncException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PublishedCosts
{
    public function __construct(private SourceSchema $schema) {}

    public function publications(int $year, int $month, ?string $before, int $limit): array
    {
        $query = DB::table('sync_runs')->where('estado', 'completada')->where('anio', $year)
            ->where(fn ($q) => $q->whereNull('mes')->orWhere('mes', $month));
        if ($before !== null) {
            $boundary = (clone $query)->where('uuid', $before)->value('id');
            if (! $boundary) {
                throw new SyncException('invalid_boundary', 'Publicación de referencia no disponible en el período.', 422);
            }
            $query->where('id', '<', $boundary);
        }
        $runs = $query->select('sync_runs.*')
            ->selectSub(DB::table('sync_cost_catalogs')->select('checksum')->whereColumn('sync_run_id', 'sync_runs.id'), 'homologacion_checksum')
            ->orderByDesc('id')->limit($limit + 1)->get();
        $more = $runs->count() > $limit;
        $page = $runs->take($limit);

        return ['data' => $page->map(fn ($run) => ['publicacion_uuid' => $run->uuid, 'publicado_en' => $run->fecha_finalizacion,
            'homologacion_checksum' => $run->homologacion_checksum,
            'source' => $this->schema->identity($run->schema_json)])->values()->all(),
            'meta' => ['next_before_uuid' => $more ? $page->last()->uuid : null]];
    }

    public function periods(int $year): array
    {
        return DB::table('sync_periods as p')
            ->join('sync_runs as r', 'r.id', '=', 'p.active_run_id')
            ->leftJoin('costos_agricolas as c', function ($join) {
                $join->on('c.sync_run_id', '=', 'p.active_run_id')->on('c.anio', '=', 'p.anio')->on('c.mes', '=', 'p.mes');
            })
            ->where('p.anio', $year)->where('r.estado', 'completada')
            ->groupBy('p.anio', 'p.mes', 'r.uuid', 'r.fecha_finalizacion')
            ->orderBy('p.mes')
            ->select(['p.anio', 'p.mes', 'r.uuid', 'r.fecha_finalizacion'])
            ->selectRaw('COUNT(c.id) AS filas')->get()
            ->map(fn ($row) => [
                'anio' => (int) $row->anio, 'mes' => (int) $row->mes,
                'publicacion_uuid' => $row->uuid, 'publicado_en' => $row->fecha_finalizacion,
                'filas' => (int) $row->filas,
            ])->all();
    }

    public function page(array $filters, ?string $cursor, int $user): array
    {
        $fingerprint = hash('sha256', json_encode($filters, JSON_THROW_ON_ERROR));
        $after = 0;
        $expires = now()->addMinutes(config('api_access.cursor_ttl_minutes'))->timestamp;
        if ($cursor !== null) {
            try {
                $state = json_decode(Crypt::decryptString($cursor), true, 16, JSON_THROW_ON_ERROR);
                if (! is_array($state) || ($state['v'] ?? null) !== 1 || ($state['user'] ?? null) !== $user || ($state['filters'] ?? null) !== $fingerprint || ! is_string($state['uuid'] ?? null) || ! Str::isUuid($state['uuid']) || ! is_int($state['after'] ?? null) || $state['after'] < 1 || ! is_int($state['expires'] ?? null) || $state['expires'] <= now()->timestamp) {
                    throw new \RuntimeException;
                }
            } catch (\Throwable) {
                throw new SyncException('invalid_cursor', 'Cursor inválido, vencido o incompatible con la consulta.', 422);
            }
            $after = $state['after'];
            $expires = $state['expires'];
            // El cursor autenticado mantiene la publicación elegida por la primera página.
            $run = DB::table('sync_runs')->where('uuid', $state['uuid'])->where('anio', $filters['anio'])
                ->where(fn ($q) => $q->whereNull('mes')->orWhere('mes', $filters['mes']))
                ->where('estado', 'completada')->first();
        } elseif (isset($filters['publicacion_uuid'])) {
            $run = DB::table('sync_runs')->where('uuid', $filters['publicacion_uuid'])->where('anio', $filters['anio'])
                ->where(fn ($q) => $q->whereNull('mes')->orWhere('mes', $filters['mes']))->where('estado', 'completada')->first();
        } else {
            $run = DB::table('sync_periods as p')->join('sync_runs as r', 'r.id', '=', 'p.active_run_id')
                ->where('p.anio', $filters['anio'])->where('p.mes', $filters['mes'])
                ->where('r.estado', 'completada')->select('r.*')->first();
        }
        if (! $run) {
            throw new SyncException('period_not_published', 'No hay una publicación disponible para el período solicitado.', 404);
        }
        if (! hash_equals($run->schema_checksum, hash('sha256', $run->schema_json)) || ! $this->schema->registered($run->schema_json)) {
            throw new SyncException('unrecognised_schema', 'La publicación requiere revisión de su esquema registrado.', 409);
        }
        $snapshot = CostCatalog::snapshot($run->id);
        $catalogUuid = $snapshot ? $run->uuid : null;
        if (isset($filters['catalogo_uuid']) && $filters['catalogo_uuid'] !== $catalogUuid) {
            if ($snapshot) {
                throw new SyncException('catalog_bound', 'La publicación ya tiene su propio catálogo.', 422);
            }
            $reference = DB::table('sync_runs')->where('uuid', $filters['catalogo_uuid'])
                ->where('estado', 'completada')->first(['id', 'uuid']);
            $snapshot = $reference ? CostCatalog::snapshot($reference->id) : null;
            if (! $snapshot) {
                throw new SyncException('catalog_not_published', 'Catálogo publicado no disponible.', 404);
            }
            $catalogUuid = $reference->uuid;
        }
        $query = DB::table('costos_agricolas')->where('sync_run_id', $run->id)
            ->where('anio', $filters['anio'])->where('mes', $filters['mes'])->where('numero_fila', '>', $after);
        foreach (['operacion' => 'Operacion', 'tabla_origen' => 'TablaOrigen'] as $filter => $column) {
            if ($filters[$filter] !== null) {
                $query->where($column, $filters[$filter]);
            }
        }
        if ($filters['fecha_desde'] !== null) {
            $query->where('fecha', '>=', $filters['fecha_desde']);
        }
        if ($filters['fecha_hasta'] !== null) {
            $query->where('fecha', '<=', $filters['fecha_hasta']);
        }
        $rows = $query->orderBy('numero_fila')->limit($filters['limite'] + 1)->get(['numero_fila', 'fecha', 'datos_json']);
        $hasMore = $rows->count() > $filters['limite'];
        $rows = $rows->take($filters['limite']);
        $schema = $this->schema->parse($run->schema_json);
        $catalog = $snapshot ? CostCatalog::parse($snapshot->payload, $snapshot->checksum) : new CostCatalog;
        $data = $rows->map(function ($row) use ($schema, $catalog) {
            $values = json_decode($row->datos_json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            foreach ($schema['columns'] as $column) {
                if (FloatCost::matches($column) && ($values[$column['name']] ?? null) !== null) {
                    // Recuperar el token numérico del JSON original, nunca del float decodificado.
                    $values[$column['name']] = FloatCost::fromJson($row->datos_json, $column['name']);
                }
            }

            return ['numero_fila' => (int) $row->numero_fila, 'fecha' => $row->fecha, 'datos' => $values,
                'homologacion' => $catalog->resolve($values)];
        })->values()->all();
        $next = $hasMore ? Crypt::encryptString(json_encode([
            'v' => 1, 'user' => $user, 'uuid' => $run->uuid, 'after' => (int) $rows->last()->numero_fila,
            'filters' => $fingerprint, 'expires' => $expires,
        ], JSON_THROW_ON_ERROR)) : null;

        return ['data' => $data, 'meta' => [
            'anio' => $filters['anio'], 'mes' => $filters['mes'],
            'publicacion_uuid' => $run->uuid, 'publicado_en' => $run->fecha_finalizacion,
            'homologacion_checksum' => $snapshot?->checksum,
            'catalogo_uuid' => $catalogUuid,
            'source' => $this->schema->identity($run->schema_json),
            'paginacion' => ['limite' => $filters['limite'], 'cantidad' => count($data), 'hay_mas' => $hasMore, 'siguiente_cursor' => $next],
        ]];
    }
}
