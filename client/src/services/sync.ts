import { mkdir, readFile, open, rename } from 'node:fs/promises';
import { createHash, randomUUID } from 'node:crypto';
import { join } from 'node:path';
import type { Period } from '../config/args.js';
import type { Environment } from '../config/env.js';
import { inPeriod, serializeRow, sha256, validateManifest, type Manifest, type WireRow, type Batch } from '../utils/protocol.js';
import { Api } from './api.js';
import { CURRENT_SOURCE_ID, LEGACY_BLOCKED_UUID } from '../config/source.js';

export interface Extractor {
  costCatalog(): Promise<string>;
  extract(period: Period, onSchema: (manifest: Manifest) => void, onRow: (row: unknown[], manifest: Manifest) => Promise<void>): Promise<Manifest>;
}
export interface RunPlan {
  uuid: string; anio: number; mes: number | null; total_esperado: number; total_lotes: number;
  checksum_total: string; schema_json: string; schema_checksum: string; origen_total: number; descartados: number;
  // Los planes preparados por versiones anteriores carecen de ambos campos.
  homologacion_json?: string; homologacion_checksum?: string;
}
export function checkCatalog(plan: Pick<RunPlan, 'homologacion_json' | 'homologacion_checksum'>) {
  const { homologacion_json: json, homologacion_checksum: checksum } = plan;
  if (json === undefined && checksum === undefined) return;
  if (typeof json !== 'string' || !json || Buffer.byteLength(json) > 1048576 || sha256(json) !== checksum) {
    throw new Error('LOCAL_CATALOG_INVALID');
  }
}
export async function extract(source: Extractor, period: Period, env: Environment, dry: boolean, directory = join('.runs', CURRENT_SOURCE_ID), options: { uuid?: string; beforeWrite?: (bytes: number) => Promise<void> } = {}) {
  const uuid = options.uuid ?? randomUUID();
  if (uuid === LEGACY_BLOCKED_UUID) throw new Error('LEGACY_UUID_RESERVED');
  if (!/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i.test(uuid)) throw new Error('UUID inválido.');
  const catalog = await source.costCatalog();
  const folder = join(directory, uuid);
  if (!dry) { await mkdir(directory, { recursive: true, mode: 0o700 }); await mkdir(folder, { mode: 0o700 }); }
  let total = 0, discarded = 0, kept = 0, number = 0;
  let rows: WireRow[] = [];
  let rowBytes = 2;
  const digest = createHash('sha256');
  const flush = async () => {
    if (!rows.length) return;
    const payload = JSON.stringify(rows);
    const batch: Batch = { numero_lote: ++number, payload, checksum: sha256(payload) };
    digest.update(`${number}:${batch.checksum}\n`);
    const content = JSON.stringify(batch);
    await options.beforeWrite?.(Buffer.byteLength(content));
    const handle = await open(join(folder, `${number}.tmp`), 'wx', 0o600);
    try { await handle.writeFile(content); await handle.sync(); } finally { await handle.close(); }
    await rename(join(folder, `${number}.tmp`), join(folder, `${number}.json`));
    rows = [];
    rowBytes = 2;
  };
  const manifest = await source.extract(period, () => {}, async (row, schema) => {
    total++;
    const json = serializeRow(row, schema);
    const fecha = row[schema.columns.findIndex(c => c.name === 'Fecha')];
    if (!inPeriod(fecha, period)) { discarded++; return; }
    kept++;
    if (!dry) {
      const item = { numero_fila: kept, datos_json: json };
      const itemBytes = Buffer.byteLength(JSON.stringify(item));
      if (itemBytes + 2 > env.MAX_BATCH_BYTES) throw new Error('Una fila excede el límite del lote.');
      if (rows.length && (rows.length >= env.BATCH_SIZE || rowBytes + itemBytes + 1 > env.MAX_BATCH_BYTES)) await flush();
      rowBytes += itemBytes + (rows.length ? 1 : 0);
      rows.push(item);
    }
  });
  if (!dry) await flush();
  const schema_json = JSON.stringify(manifest);
  const plan: RunPlan = { uuid, anio: period.anio, mes: period.mes ?? null, total_esperado: kept, total_lotes: number, checksum_total: digest.digest('hex'), schema_json, schema_checksum: sha256(schema_json), origen_total: total, descartados: discarded };
  plan.homologacion_json = catalog;
  plan.homologacion_checksum = sha256(catalog);
  checkCatalog(plan);
  if (!dry) {
    const approved = validateManifest(JSON.parse(await readFile(env.SQL_SCHEMA_FILE, 'utf8')));
    if (JSON.stringify(approved) !== schema_json) throw new Error('El esquema real no coincide con el esquema revisado. Ejecute inspect:schema y revise las migraciones.');
    await options.beforeWrite?.(Buffer.byteLength(JSON.stringify(plan)));
    const handle = await open(join(folder, 'plan.tmp'), 'wx', 0o600);
    try { await handle.writeFile(JSON.stringify(plan)); await handle.sync(); } finally { await handle.close(); }
    await rename(join(folder, 'plan.tmp'), join(folder, 'plan.json'));
  }
  return { plan, manifest, folder };
}
export async function upload(api: Api, plan: RunPlan, folder: string) {
  validateManifest(JSON.parse(plan.schema_json));
  if (plan.uuid === LEGACY_BLOCKED_UUID) throw new Error('LEGACY_UUID_RESERVED');
  checkCatalog(plan);
  const receipt = await api.call<{ homologacion_checksum?: string | null }>('/api/v1/sync/runs', plan);
  if ((receipt.homologacion_checksum ?? null) !== (plan.homologacion_checksum ?? null)) throw new Error('REMOTE_PLAN_MISMATCH');
  for (let i = 1; i <= plan.total_lotes; i++) {
    const batch = JSON.parse(await readFile(join(folder, `${i}.json`), 'utf8')) as Batch;
    if (batch.numero_lote !== i || sha256(batch.payload) !== batch.checksum) throw new Error('Lote local alterado; se detiene el envío.');
    await api.call(`/api/v1/sync/runs/${plan.uuid}/batches`, batch);
  }
  const result = await api.call<{ estado: string; total_recibido: number }>(`/api/v1/sync/runs/${plan.uuid}/complete`, { checksum_total: plan.checksum_total });
  if (result.estado !== 'completada' || result.total_recibido !== plan.total_esperado) throw new Error('No se confirmó la recepción completa.');
  return result;
}
