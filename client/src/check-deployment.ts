import dotenv from 'dotenv';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { environmentSchema } from './config/env.js';
import { CURRENT_PROCEDURE, CURRENT_SCHEMA_FILE, CURRENT_SOURCE_ID } from './config/source.js';
import { failureCode } from './automation/runner.js';
import { Store } from './automation/store.js';
import { schedule } from './automation/calendar.js';
import type { Publication } from './automation/transfer.js';
import { Api } from './services/api.js';
import { Source } from './database/source.js';
import { sha256 } from './utils/protocol.js';

// El instalador usa el directorio del cliente activo, incluso con dist en preparación.
async function main() {
  dotenv.config({ quiet: true });
  const env = environmentSchema.parse({
    ...process.env, API_BASE_URL: process.env.AUTO_API_BASE_URL ?? 'https://api.labour.agrocalera.app',
    API_TOKEN: '', API_TOKEN_FILE: resolve(process.env.AUTO_TOKEN_FILE ?? '.secrets/vps-sync-token'),
    HTTP_RETRIES: 0, REQUEST_TIMEOUT_MS: 30000, SQL_SCHEMA_FILE: CURRENT_SCHEMA_FILE,
  });
  if (env.API_BASE_URL !== 'https://api.labour.agrocalera.app' || env.SQL_SERVER !== '192.168.136.3' || env.SQL_PORT !== 1433) throw new Error('SOURCE_NOT_ALLOWED');
  const schema = sha256(await readFile(env.SQL_SCHEMA_FILE, 'utf8'));
  if (schema !== 'fccdf733fd8125cbbd3ed54179713ec18f0305c775f2bf7646692218f4eb48f9') throw new Error('APPROVED_SCHEMA_INVALID');
  const binding = sha256(JSON.stringify([env.API_BASE_URL, env.SQL_SERVER, env.SQL_PORT, env.SQL_DATABASE, CURRENT_PROCEDURE, schema]));
  await readFile(resolve('.automation', CURRENT_SOURCE_ID, 'state.json'), 'utf8');
  const state = await new Store(process.cwd(), binding).load();
  if (state.pending) throw new Error('INVALID_PENDING_STATE');
  const api = new Api(env);
  for (const { anio, mes } of schedule('daily').periods) {
    const remote = await api.call<Publication>('/api/v1/sync/publication?anio=' + anio + '&mes=' + mes);
    if (remote.homologacion_version !== 1) throw new Error('SERVER_CATALOG_UNSUPPORTED');
    if (remote.anio !== anio || remote.mes !== mes) throw new Error('REMOTE_PERIOD_MISMATCH');
    if (remote.pending) throw new Error('UNTRACKED_REMOTE_PENDING_RUN');
    const active = remote.active;
    if (active && !active.verificado) throw new Error('ACTIVE_PUBLICATION_NOT_VERIFIED');
    const local = active && state.records[active.uuid];
    const catalog = active?.homologacion_checksum;
    if (catalog && local && (local.homologacion_checksum !== catalog || local.checksum_total !== active.checksum_total
      || local.total_esperado !== active.filas_publicadas)) throw new Error('REMOTE_PLAN_MISMATCH');
    console.log(JSON.stringify({ anio, mes, homologacion_version: remote.homologacion_version, uuid: active?.uuid,
      filas: active?.filas_publicadas, verificado: active?.verificado, catalogo_en_publicacion: !!catalog,
      coincide_con_cliente: !!catalog && !!local && local.status === 'verified' }));
  }
  const source = new Source(env);
  try {
    await source.connect();
    const catalog = JSON.parse(await source.costCatalog());
    console.log(JSON.stringify({ interna: catalog.interna.length, sap: catalog.sap.length, envio: false }));
  } finally { await source.close(); }
}
main().catch(error => { console.error(failureCode(error)); process.exitCode = 1; });
