import type { Manifest } from '../src/utils/protocol.js';
export const catalog = JSON.stringify({ version: 1,
  interna: [{ ug: '307', cc: '020401', codigo: '990001', nombre: 'Ejemplo', grupo: 'Grupo', subgrupo: 'Subgrupo' }],
  sap: [{ ug: '30799001', cc: '020401', codigo: 'Ñ000000001', nombre: 'Ejemplo SAP' }] });
export const manifest: Manifest = { version:1, database:'CASABLANCA', procedure:'dbo.SPWConsumoMes', columns:[
  { name:'Fecha', type:'DateTime2', nullable:false, precision:null, scale:7, length:8 },
  { name:'ImporteFixture', type:'Decimal', nullable:true, precision:38, scale:8, length:17 },
  { name:'DetalleFixture', type:'NVarChar', nullable:true, precision:null, scale:null, length:100 },
] };
export const row = ['2026-09-01T12:30:00.1234567','123456789012345678901234567890.12345678',' Texto sintético á漢字 😀 '];
