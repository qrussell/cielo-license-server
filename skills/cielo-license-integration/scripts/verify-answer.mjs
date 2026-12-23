#!/usr/bin/env node
// Check a Cielo License Server answer's signature (v1 "signature", v2 "signature2" or v3 "signature3").
// Node 18+, no dependencies.
//
// Library use:
//   import { verify } from './verify-answer.mjs';
//   verify(answer, 'update', 'acme-widgets', 'example.com', { '3f9a0c1d2e4b5a69': '<base64 key>' });
//
// CLI use:
//   node verify-answer.mjs answer.json update acme-widgets example.com keys.json [--v2|--v3]
//   (exit 0 = valid, 1 = refused)

import { createPublicKey, verify as edVerify } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const FIELDS_V1 = ['status', 'expires', 'updates_end', 'new_version', 'package', 'package_sha256', 'includes'];
const FIELDS_V2 = [...FIELDS_V1, 'offers', 'unlicensed', 'buy_url', 'features'];
const FIELDS_V3 = [...FIELDS_V2, 'terms']; // terms is a JSON text: verify it first, then JSON.parse() it
const FIELDS = { 1: FIELDS_V1, 2: FIELDS_V2, 3: FIELDS_V3 };
const MAX_SKEW = 86400;
// DER prefix of an Ed25519 SubjectPublicKeyInfo; the raw 32-byte key follows.
const SPKI_PREFIX = Buffer.from('302a300506032b6570032100', 'hex');

export function normaliseDomain(host) {
  let h = String(host).trim().toLowerCase();
  if (h.includes('://')) h = h.split('://')[1];
  h = h.split('/')[0];
  return h.startsWith('www.') ? h.slice(4) : h;
}

function text(value) {
  if (value === null || value === undefined || typeof value === 'object') return '';
  if (typeof value === 'boolean') return value ? '1' : '';
  return String(value);
}

export function signedText(answer, action, product, site, ts, version = 1) {
  const lines = [`cls-sig-v${version}`, action, site, product];
  for (const f of FIELDS[version]) lines.push(text(answer[f]));
  lines.push(String(ts));
  return Buffer.from(lines.join('\n'), 'utf8');
}

export function verify(answer, action, product, myDomain, publicKeys, { version = 1, now = Date.now() / 1000, maxSkew = MAX_SKEW } = {}) {
  if (!answer || typeof answer !== 'object') return false;
  const sig = answer[version === 1 ? 'signature' : `signature${version}`];
  if (!sig || typeof sig !== 'object') return false;
  const kid = String(sig.kid ?? '');
  const keyB64 = publicKeys[kid];
  if (!kid || !keyB64 || !sig.sig) return false;
  const site = String(sig.site ?? '');
  const ts = Number.parseInt(sig.ts, 10);
  if (!Number.isFinite(ts) || site !== normaliseDomain(myDomain)) return false;
  if (Math.abs(now - ts) > maxSkew) return false;
  const signature = Buffer.from(String(sig.sig), 'base64');
  const raw = Buffer.from(String(keyB64), 'base64');
  if (signature.length !== 64 || raw.length !== 32) return false;
  try {
    const key = createPublicKey({ key: Buffer.concat([SPKI_PREFIX, raw]), format: 'der', type: 'spki' });
    return edVerify(null, signedText(answer, action, product, site, ts, version), key, signature);
  } catch {
    return false;
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const [file, action, product, domain, keysFile] = process.argv.slice(2);
  if (!keysFile) {
    console.log('usage: node verify-answer.mjs answer.json <action> <product> <domain> keys.json [--v2|--v3]');
    process.exit(2);
  }
  const ok = verify(
    JSON.parse(readFileSync(file, 'utf8')), action, product, domain,
    JSON.parse(readFileSync(keysFile, 'utf8')),
    { version: process.argv.includes('--v3') ? 3 : process.argv.includes('--v2') ? 2 : 1 },
  );
  console.log(ok ? 'valid' : 'refused');
  process.exit(ok ? 0 : 1);
}
