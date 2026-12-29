<?php

namespace Tests\Unit;

use App\Exceptions\SyncException;
use App\Services\CostCatalog;
use PHPUnit\Framework\TestCase;

class CostCatalogTest extends TestCase
{
    private const INTERNAL = ['ug' => '30702', 'cc' => '020401', 'codigo' => '990001', 'nombre' => 'Interno', 'grupo' => 'Grupo', 'subgrupo' => 'Subgrupo'];

    private const SAP = ['ug' => '30702999', 'cc' => '020401', 'codigo' => '0000000001', 'nombre' => 'SAP'];

    private const ROW = ['UGDet' => '30702999-Unidad', 'CCDet' => '020401-Centro', 'UPDet' => '40100000-Proyecto', 'TablaOrigen' => 'RRHH'];

    private function catalog(array $internal, array $sap): CostCatalog
    {
        $json = json_encode(['version' => 1, 'interna' => $internal, 'sap' => $sap], JSON_THROW_ON_ERROR);

        return CostCatalog::parse($json, hash('sha256', $json));
    }

    public function test_internal_grouping_never_substitutes_the_original_sap_key(): void
    {
        $catalog = $this->catalog([self::INTERNAL, ['ug' => '307', 'codigo' => '990002'] + self::INTERNAL], [
            self::SAP, ['cc' => '990001', 'codigo' => 'OTHER'] + self::SAP,
        ]);
        $result = $catalog->resolve(self::ROW);
        $this->assertSame('30702', $result['UGCodigoInterno']);
        $this->assertSame('020401', $result['CCCodigo']);
        $this->assertSame('990001', $result['CCIndirectoCodigo']);
        $this->assertSame('0000000001', $result['CECOSAP']);
        $other = $catalog->resolve(['UGDet' => '30703999-Otra'] + self::ROW);
        $this->assertSame('990002', $other['CCIndirectoCodigo']);
        $this->assertNull($other['CECOSAP']);
        $this->assertSame('SIN_HOMOLOGACION', $other['EstadoHomologacionSAP']);
        $this->assertSame('SIN_CLAVE', $catalog->resolve(['CCDet' => 'Produccion'] + self::ROW)['EstadoHomologacionInterna']);
        $this->assertSame('SIN_CLAVE', $catalog->resolve(['UGDet' => null] + self::ROW)['EstadoHomologacionSAP']);
    }

    public function test_project_rule_is_specific_to_rrhh(): void
    {
        $catalog = $this->catalog([self::INTERNAL], [self::SAP]);
        foreach (['10100000', '20100000'] as $up) {
            $row = ['UPDet' => $up.'-Ejemplo'] + self::ROW;
            $result = $catalog->resolve($row);
            $this->assertSame('NO_APLICA', $result['EstadoHomologacionSAP']);
            $this->assertNull($result['CECOSAP']);
            $this->assertSame('HOMOLOGADO', $result['EstadoHomologacionInterna']);
            $this->assertSame('HOMOLOGADO', $catalog->resolve(['TablaOrigen' => 'Otro'] + $row)['EstadoHomologacionSAP']);
        }
        $this->assertSame('SIN_CLAVE', $catalog->resolve(['UPDet' => null] + self::ROW)['EstadoHomologacionSAP']);
    }

    public function test_conflicts_are_order_independent_and_never_select_an_arbitrary_target(): void
    {
        $internal = [self::INTERNAL, self::INTERNAL, ['codigo' => '990002'] + self::INTERNAL];
        $sap = [self::SAP, self::SAP, ['nombre' => 'Otro'] + self::SAP];
        $result = $this->catalog($internal, $sap)->resolve(self::ROW);
        $this->assertSame($result, $this->catalog(array_reverse($internal), array_reverse($sap))->resolve(self::ROW));
        $this->assertSame('AMBIGUO', $result['EstadoHomologacionInterna']);
        $this->assertNull($result['CCIndirectoCodigo']);
        $this->assertNull($result['CCDetHomologado']);
        $this->assertSame('NOMBRE_AMBIGUO', $result['EstadoHomologacionSAP']);
        $this->assertSame('0000000001', $result['CECOSAP']);
        $this->assertNull($result['CECOSAPNombre']);
    }

    public function test_rejects_partial_keys_and_unknown_fields(): void
    {
        foreach ([['ug' => '307'], ['cc' => 20401], ['codigo' => ''], ['importe' => 1]] as $invalid) {
            try {
                $this->catalog([self::INTERNAL], [$invalid + self::SAP]);
                $this->fail('Se aceptó un catálogo inválido');
            } catch (SyncException $exception) {
                $this->assertSame('invalid_catalog', $exception->errorCode);
            }
        }
    }
}
