import { EventEmitter } from 'node:events';
import { describe,it,expect,vi,beforeEach } from 'vitest';
const state=vi.hoisted(()=>({database:'CASABLANCA',credentials:[] as unknown[],request:undefined as any,pool:undefined as any}));
vi.mock('mssql',async()=>{
  const {EventEmitter}=await import('node:events');
  const int=()=>({}); const date=()=>({}); const decimal=()=>({});
  const {readFileSync}=await import('node:fs');
  const sqlTypes:Record<string,any>={Int:int,DateTime2:date,Decimal:decimal,DateTime:()=>({}),VarChar:()=>({}),NVarChar:()=>({}),Money:()=>({}),Numeric:()=>({}),Float:()=>({})};
  class Request extends EventEmitter {
    stream=false; arrayRowMode=false; params:unknown[]=[]; paused=false; canceled=false;
    input(...args:unknown[]) { this.params.push(args); return this; }
    async query(text:string) { expect(text).toBe('SELECT DB_NAME() AS database_name'); return {recordset:[{database_name:state.database}]}; }
    pause() { this.paused=true; } resume() { this.paused=false; } cancel() { this.canceled=true; }
    async execute(name:string) {
      expect(name).toBe('dbo.SPWConsumoMes');
      expect(this.stream).toBe(true); expect(this.arrayRowMode).toBe(true);
      const real=JSON.parse(readFileSync('../docs/source-schema.json','utf8'));
      this.emit('recordset',real.columns.map((c:any)=>({...c,type:sqlTypes[c.type]})));
      this.emit('row',['2026-09-01T00:00:00.0000000','0.12345678']);
      return {};
    }
  }
  class ConnectionPool extends EventEmitter {
    closed=false; constructor(config:unknown) {super(); state.credentials.push(config); state.pool=this;}
    async connect() {return this;} async close() {this.closed=true;}
    request() { const r=new Request(); state.request=r; return r; }
  }
  return {default:{ConnectionPool,Int:int,TYPES:sqlTypes}};
});
import {Source} from '../src/database/source.js';
import {environmentSchema} from '../src/config/env.js';
import {catalog} from './fixtures.js';
beforeEach(()=>{state.database='CASABLANCA';state.credentials.length=0;});
describe('conexión y ejecución de origen con mssql simulado',()=>{
  it('lee ambas homologaciones por separado del SP y rechaza catálogos vacíos', async()=>{
    const source=new Source(environmentSchema.parse({SQL_USERNAME:'fixture',SQL_PASSWORD:'fixture'}));
    await source.connect();
    const {interna,sap}=JSON.parse(catalog);
    const query=vi.fn().mockResolvedValueOnce({recordsets:[interna,sap]}).mockResolvedValueOnce({recordsets:[interna,[]]});
    state.pool.request=()=>({query});
    expect(await source.costCatalog()).toBe(catalog);
    const sql=query.mock.calls[0]![0];
    expect(sql).toContain('dbo.SPWHomologacionOverheadGeneral');
    expect(sql).toContain('dbo.SAPHCECOS');
    expect(sql).not.toMatch(/INSERT|UPDATE|DELETE|TOP 1|CostoCampaña/i);
    await expect(source.costCatalog()).rejects.toThrow('SOURCE_CATALOG_INVALID');
    await source.close();
  });
  it('fija CASABLANCA, verifica DB_NAME y parametriza Año/Mes',async()=>{
    const source=new Source(environmentSchema.parse({SQL_USERNAME:'fixture',SQL_PASSWORD:'fixture'}));
    await source.connect(); const schemas:unknown[]=[]; const rows:unknown[]=[];
    await source.extract({anio:2026,mes:9},m=>schemas.push(m),async r=>{rows.push(r);});
    expect(state.credentials[0]).toMatchObject({database:'CASABLANCA',options:{encrypt:true,trustServerCertificate:false}});
    expect(state.request.params).toEqual([['Año',expect.any(Function),2026],['Mes',expect.any(Function),9]]);
    expect(schemas).toHaveLength(1); expect(rows).toHaveLength(1);
    await source.close(); expect(state.pool.closed).toBe(true);
  });
  it('cierra y rechaza si el servidor responde con otra base',async()=>{
    state.database='Genesys'; const source=new Source(environmentSchema.parse({SQL_USERNAME:'fixture',SQL_PASSWORD:'fixture'}));
    await expect(source.connect()).rejects.toThrow('no permitida'); expect(state.pool.closed).toBe(true);
  });
  it('propaga errores de validación de filas y cancela la solicitud',async()=>{
    const source=new Source(environmentSchema.parse({SQL_USERNAME:'fixture',SQL_PASSWORD:'fixture'})); await source.connect();
    await expect(source.extract({anio:2026},()=>{},async()=>{throw new Error('fixture validation');})).rejects.toThrow('fixture validation');
    expect(state.request.canceled).toBe(true); await source.close();
  });
});
