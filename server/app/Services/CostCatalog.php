<?php

namespace App\Services;

use App\Exceptions\SyncException;
use Illuminate\Support\Facades\DB;

final class CostCatalog
{
    private array $internal = [];

    private array $sap = [];

    public static function snapshot(int $runId): ?object
    {
        $row = DB::table('sync_cost_catalogs')->where('sync_run_id', $runId)->first();
        if ($row && ! hash_equals($row->checksum, hash('sha256', $row->payload))) {
            throw new SyncException('corrupt_catalog', 'Falló la integridad de la homologación.');
        }

        return $row;
    }

    public static function parse(string $json, string $checksum): self
    {
        if (strlen($json) > 1048576 || ! hash_equals($checksum, hash('sha256', $json))) {
            throw new SyncException('catalog_checksum', 'Tamaño o checksum de homologación incorrecto.', 422);
        }
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            self::invalid();
        }
        if (($data['version'] ?? null) !== 1 || count($data) !== 3) {
            self::invalid();
        }
        $catalog = new self;
        $catalog->internal = self::index($data['interna'] ?? null, true);
        $catalog->sap = self::index($data['sap'] ?? null, false);

        return $catalog;
    }

    private static function invalid(): never
    {
        throw new SyncException('invalid_catalog', 'Formato de homologación inválido o catálogo vacío.', 422);
    }

    private static function index(mixed $rows, bool $internal): array
    {
        if (! is_array($rows) || ! array_is_list($rows) || ! $rows || count($rows) > 10000) {
            self::invalid();
        }
        $patterns = [
            'ug' => $internal ? '/^(?:[0-9]{3}|[0-9]{5}|[0-9]{8})$/D' : '/^[A-Za-z0-9]{8}$/D',
            'cc' => '/^[0-9]{6}$/D',
            'codigo' => $internal ? '/^[0-9]{6}$/D' : '/^[\p{L}0-9]{1,10}$/uD',
        ];
        $names = $internal ? ['nombre', 'grupo', 'subgrupo'] : ['nombre'];
        $index = [];
        foreach ($rows as $row) {
            if (! is_array($row) || count($row) !== 3 + count($names)) {
                self::invalid();
            }
            foreach ($patterns as $field => $pattern) {
                if (! is_string($row[$field] ?? null) || ! preg_match($pattern, trim($row[$field]))) {
                    self::invalid();
                }
                $row[$field] = trim($row[$field]);
            }
            $key = $row['ug'].'|'.$row['cc'];
            $entry = ['codigo' => $row['codigo'], 'estado' => 'HOMOLOGADO'];
            foreach ($names as $field) {
                if (! array_key_exists($field, $row) || ($row[$field] !== null && (! is_string($row[$field]) || mb_strlen($row[$field]) > 255))) {
                    self::invalid();
                }
                $name = trim($row[$field] ?? '');
                $entry[$field] = $name === '' ? null : $name;
            }
            // Una clave siempre resuelve a un solo resultado, sin depender del orden SQL.
            if (isset($index[$key])) {
                $previous = $index[$key];
                if ($previous['codigo'] !== $entry['codigo']) {
                    $index[$key] = ['codigo' => null, 'estado' => 'AMBIGUO'];

                    continue;
                }
                $entry['estado'] = $previous['estado'];
                foreach ($names as $field) {
                    if ($previous[$field] !== $entry[$field]) {
                        $entry[$field] = null;
                        $entry['estado'] = 'NOMBRE_AMBIGUO';
                    }
                }
            }
            $index[$key] = $entry;
        }

        return $index;
    }

    private static function code(?string $detail, string $pattern): ?string
    {
        $code = trim(explode('-', $detail ?? '', 2)[0]);

        return preg_match($pattern, $code) ? $code : null;
    }

    private static function label(?string $code, int $length, ?string $name): ?string
    {
        return $code !== null && $name !== null ? substr($code, 0, $length).'-'.$name : null;
    }

    public function resolve(array $values): array
    {
        $ug = self::code($values['UGDet'] ?? null, '/^[0-9]{7}[A-Za-z0-9]$/D');
        $cc = self::code($values['CCDet'] ?? null, '/^[0-9]{6}$/D');
        $up = self::code($values['UPDet'] ?? null, '/^[0-9]{8}$/D');
        $ugInternal = match (true) {
            $ug === null => null,
            in_array(substr($ug, 0, 5), ['30601', '30702'], true) => substr($ug, 0, 5),
            str_starts_with($ug, '307') => '307',
            default => $ug,
        };
        $missing = ! $this->internal ? 'SIN_CATALOGO' : ($ug === null || $cc === null ? 'SIN_CLAVE' : 'SIN_HOMOLOGACION');
        $internal = $this->internal[$ugInternal.'|'.$cc] ?? ['estado' => $missing];
        $code = $internal['codigo'] ?? null;
        // SAP usa la pareja original completa. La regla de proyecto de
        // SPWNoTificacionMOSAP corresponde únicamente a movimientos RRHH.
        $sap = $this->sap[$ug.'|'.$cc] ?? ['estado' => $missing];
        if ($this->sap && strtoupper(trim($values['TablaOrigen'] ?? '')) === 'RRHH') {
            if ($up === null) {
                $sap = ['estado' => 'SIN_CLAVE'];
            } elseif (! in_array(substr($up, 0, 3), ['199', '401'], true)) {
                $sap = ['estado' => 'NO_APLICA'];
            }
        }

        return [
            'UGCodigo' => $ug, 'CCCodigo' => $cc, 'UPDetCodigo' => $up,
            'UGCodigoInterno' => $ugInternal,
            'CCIndirectoCodigo' => $code, 'CCIndirectoNombre' => $internal['nombre'] ?? null,
            'CCostoHomologado' => self::label($code, 2, $internal['grupo'] ?? null),
            'CCosto1Homologado' => self::label($code, 4, $internal['subgrupo'] ?? null),
            'CCDetHomologado' => self::label($code, 6, $internal['nombre'] ?? null),
            'EstadoHomologacionInterna' => $internal['estado'],
            'CECOSAP' => $sap['codigo'] ?? null, 'CECOSAPNombre' => $sap['nombre'] ?? null,
            'EstadoHomologacionSAP' => $sap['estado'],
        ];
    }
}
