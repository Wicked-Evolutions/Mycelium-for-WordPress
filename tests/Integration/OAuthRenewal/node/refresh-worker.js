'use strict';

/* A fresh bridge process for the retained OAuth recovery integration gate. */

const crypto = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');
const http = require('node:http');
const https = require('node:https');
const { URL } = require('node:url');

const bridgeRoot = '/bridge';
const { TokenManager } = require(`${bridgeRoot}/lib/auth/token-manager`);
const { CredentialCoordinator } = require(`${bridgeRoot}/lib/auth/credential-coordinator`);
const { FileSecretStore } = require('./file-secret-store');

function hash(value) {
  return crypto.createHash('sha256').update(String(value)).digest('hex').slice(0, 16);
}

function configAuth(siteId, site, tokenEndpoint) {
  const auth = site.auth;
  return {
    siteId,
    tokenEndpoint,
    clientId: auth.client_id,
    credentialPairRef: auth.credential_pair_ref,
    credentialGeneration: auth.credential_generation,
    credentialIdentity: auth.credential_identity,
    credentialPairSlot: auth.credential_pair_slot,
    accessTokenExpiresAt: auth.access_token_expires_at,
    refreshTokenExpiresAt: auth.refresh_token_expires_at,
    authorizationExpiresAt: auth.authorization_expires_at,
    nextRefreshAt: auth.next_refresh_at,
    authStatus: site.auth_status || 'active',
  };
}

async function authenticatedMcpInitialize(resourceEndpoint, accessToken) {
  const url = new URL(resourceEndpoint);
  const body = JSON.stringify({
    jsonrpc: '2.0', id: 'ordinary-renewal', method: 'initialize',
    params: { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'oauth-renewal-integration', version: '1' } },
  });
  const response = await new Promise((resolve, reject) => {
    const request = (url.protocol === 'https:' ? https : http).request(url, {
      method: 'POST', headers: {
        Authorization: `Bearer ${accessToken}`,
        'Content-Type': 'application/json', Accept: 'application/json, text/event-stream',
        'Content-Length': Buffer.byteLength(body),
      },
    }, (res) => {
      const chunks = [];
      res.on('data', (chunk) => chunks.push(chunk));
      res.on('end', () => resolve({ status: res.statusCode, body: Buffer.concat(chunks).toString('utf8') }));
    });
    request.on('error', reject);
    request.end(body);
  });
  const parsed = JSON.parse(response.body);
  if (response.status !== 200 || parsed.id !== 'ordinary-renewal' || !parsed.result) {
    throw new Error('Authenticated MCP initialize did not return a successful JSON-RPC response');
  }
}

async function main() {
  const [configPath, secretRoot, stateRoot, tokenEndpoint, siteId = 'integration', mode = 'force', resourceEndpoint = ''] = process.argv.slice(2);
  if (!configPath || !secretRoot || !stateRoot || !tokenEndpoint) throw new Error('Missing refresh-worker arguments');
  const config = JSON.parse(await fs.readFile(configPath, 'utf8'));
  const site = config.sites && config.sites[siteId];
  if (!site || !site.auth) throw new Error('Missing disposable OAuth site configuration');
  const coordinator = new CredentialCoordinator({
    secretStore: new FileSecretStore(secretRoot), configPath, siteId, deps: { stateRoot },
  });
  const siteAuth = configAuth(siteId, site, tokenEndpoint);
  const result = await new TokenManager({
    secretStore: new FileSecretStore(secretRoot), allowInsecure: true, credentialCoordinator: coordinator,
  }).getAccessToken(siteAuth, mode === 'force' ? { forceRefresh: true } : {});
  if (resourceEndpoint) await authenticatedMcpInitialize(resourceEndpoint, result.accessToken);
  process.stdout.write(`${JSON.stringify({
    kind: 'success', refreshed: result.refreshed === true,
    generation: hash((result.updatedAuth && result.updatedAuth.credentialGeneration) || siteAuth.credentialGeneration),
    authenticatedMcp: !!resourceEndpoint,
  })}\n`);
}

main().catch((error) => {
  // Deliberately omit response bodies, configuration, and credential values.
  process.stdout.write(`${JSON.stringify({
    kind: 'error', code: error && error.code || 'unknown',
    message: error && error.message || 'unknown',
  })}\n`);
  process.exitCode = 1;
});
