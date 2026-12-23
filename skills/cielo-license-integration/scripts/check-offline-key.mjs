#!/usr/bin/env node
// Check an offline key from a Cielo License Server: a license an app checks by itself.
// Node 18+, no dependencies. The statuses are explained in check_offline_key.py.
//
// Library use:
//   import { check } from './check-offline-key.mjs';
//   const { status, license } = check(text, 'acme-studio', myComputerId, { '3f9a0c1d2e4b5a69': '<base64 key>' });
//
// CLI use:
//   node check-offline-key.mjs acme.license acme-studio <computer id> keys.json
//   (exit 0 = valid, 1 = anything else)

import { createPublicKey, verify as edVerify } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const PREFIX = 'CIELO1';
const CONTEXT = 'cls-key-v1\n';
// DER prefix of an Ed25519 SubjectPublicKeyInfo; the raw 32-byte key follows.
const SPKI_PREFIX = Buffer.from('302a300506032b6570032100', 'hex');

/** The key's contents when a built-in public key signed it, else null. */
export function read(text, publicKeys) {
  const parts = String(text).replace(/\s+/g, '').split('.'); // Emails and copying may have wrapped the line.
  if (parts.length !== 3 || parts[0] !== PREFIX) return null;
  try {
    const data = JSON.parse(Buffer.from(parts[1], 'base64url').toString('utf8'));
    if (!Object.hasOwn(publicKeys, data.kid)) return null;
    const key = createPublicKey({ key: Buffer.concat([SPKI_PREFIX, Buffer.from(publicKeys[data.kid], 'base64')]), format: 'der', type: 'spki' });
    const ok = edVerify(null, Buffer.from(CONTEXT + parts[1], 'utf8'), key, Buffer.from(parts[2], 'base64url'));
    return ok && data.v === 1 ? data : null;
  } catch {
    return null;
  }
}

export function check(text, product, computerId, publicKeys, now = Date.now() / 1000) {
  const license = read(text, publicKeys);
  if (!license) return { status: 'invalid', license: null };
  const today = new Date(now * 1000).toISOString().slice(0, 10);
  let status = 'valid';
  if (![product, 'all-access'].includes(license.product)) status = 'wrong_product';
  else if (license.site && license.site !== String(computerId).trim().toLowerCase()) status = 'wrong_computer';
  else if (now < license.issued - 86400) status = 'clock';
  else if (license.until && today > license.until) status = 'ended'; // Dates count through that day, UTC.
  else if (license.expires !== 'lifetime' && today > license.expires) status = 'expired';
  return { status, license };
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const [file, product, computerId, keysFile] = process.argv.slice(2);
  if (!keysFile) {
    console.log('usage: node check-offline-key.mjs acme.license <product> <computer id> keys.json');
    process.exit(2);
  }
  const { status, license } = check(readFileSync(file, 'utf8'), product, computerId, JSON.parse(readFileSync(keysFile, 'utf8')));
  console.log(status);
  if (license) console.log(JSON.stringify(license, null, 2));
  process.exit(status === 'valid' ? 0 : 1);
}
