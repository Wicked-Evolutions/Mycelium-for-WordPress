'use strict';

/*
 * Disposable test-only SecretStore for cross-process integration coverage.
 * Every value lives in a private temporary directory which run.sh destroys;
 * callers must never print its contents. Production uses the OS keychain.
 */

const crypto = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');

class FileSecretStore {
  constructor(root) {
    if (!root) throw new Error('FileSecretStore requires a private temporary root');
    this.root = root;
  }

  _file(service, account) {
    return path.join(this.root, crypto.createHash('sha256').update(`${service}\u0000${account}`).digest('hex'));
  }

  async get(service, account) {
    try { return await fs.readFile(this._file(service, account), 'utf8'); }
    catch (error) { if (error.code === 'ENOENT') return null; throw error; }
  }

  async set(service, account, secret) {
    if (typeof secret !== 'string') throw new TypeError('SecretStore.set: secret must be a string');
    await fs.mkdir(this.root, { recursive: true, mode: 0o700 });
    const target = this._file(service, account);
    const temporary = `${target}.${process.pid}.${crypto.randomBytes(8).toString('hex')}.tmp`;
    await fs.writeFile(temporary, secret, { mode: 0o600, flag: 'wx' });
    await fs.rename(temporary, target);
  }

  async delete(service, account) {
    try { await fs.unlink(this._file(service, account)); return true; }
    catch (error) { if (error.code === 'ENOENT') return false; throw error; }
  }

  async findAll() {
    throw new Error('FileSecretStore.findAll is intentionally unavailable to this integration harness');
  }
}

module.exports = { FileSecretStore };
