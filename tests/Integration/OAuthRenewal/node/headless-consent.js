'use strict';

/*
 * Real bridge / real WordPress headless HTTP consent flow.
 * This follows the server-rendered, JavaScript-free login and consent form
 * with a cookie jar and lets the bridge loopback listener receive the redirect.
 * It is protocol/route coverage, not visual-browser rendering coverage.
 */

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs/promises');
const http = require('node:http');
const https = require('node:https');
const { spawn } = require('node:child_process');
const { URL, URLSearchParams } = require('node:url');

const bridgeRoot = '/bridge';
const { OAuthClient } = require(`${bridgeRoot}/lib/auth/oauth-client`);
const { FreshEachTimeIdentityProvider } = require(`${bridgeRoot}/lib/auth/fresh-each-time-identity`);
const { CredentialCoordinator } = require(`${bridgeRoot}/lib/auth/credential-coordinator`);
const { FileSecretStore } = require('./file-secret-store');

const siteUrl = process.env.OAUTH_RENEWAL_SITE_URL;
const adminUser = process.env.OAUTH_RENEWAL_ADMIN_USER;
const adminPassword = process.env.OAUTH_RENEWAL_ADMIN_PASSWORD;
assert.ok(siteUrl && adminUser && adminPassword, 'Missing disposable OAuth integration environment.');

class CookieJar {
  constructor() { this.cookies = new Map(); }
  add(value) {
    const first = value.split(';', 1)[0];
    const index = first.indexOf('=');
    if (index > 0) this.cookies.set(first.slice(0, index), first.slice(index + 1));
  }
  header() { return [...this.cookies.entries()].map(([name, value]) => `${name}=${value}`).join('; '); }
}

async function request(rawUrl, { method = 'GET', headers = {}, body = null, jar } = {}) {
  const url = new URL(rawUrl);
  const transport = url.protocol === 'https:' ? https : http;
  return new Promise((resolve, reject) => {
    const req = transport.request(url, { method, headers: { ...headers, ...(jar?.header() ? { Cookie: jar.header() } : {}) } }, (res) => {
      const chunks = [];
      res.on('data', (chunk) => chunks.push(chunk));
      res.on('end', () => {
        if (jar && Array.isArray(res.headers['set-cookie'])) for (const value of res.headers['set-cookie']) jar.add(value);
        resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks).toString('utf8') });
      });
    });
    req.on('error', reject);
    if (body) req.write(body);
    req.end();
  });
}

function responseHeader(response, name) {
  const value = response.headers[name.toLowerCase()];
  return Array.isArray(value) ? value[0] : value;
}

function parseInputs(html) {
  const fields = new URLSearchParams();
  for (const tag of html.match(/<input\b[^>]*>/gi) || []) {
    const name = /\bname="([^"]+)"/i.exec(tag)?.[1];
    const value = /\bvalue="([^"]*)"/i.exec(tag)?.[1] || '';
    if (!name || (/type="checkbox"/i.test(tag) && !/\bchecked\b/i.test(tag))) continue;
    fields.append(name, value);
  }
  return fields;
}

async function completeConsent(authorizeUrl) {
  const jar = new CookieJar();
  const first = await request(authorizeUrl, { jar });
  assert.equal(first.status, 302, 'Authorize endpoint must redirect an anonymous user to login.');
  const loginUrl = new URL(responseHeader(first, 'location'), siteUrl).toString();
  assert.match(loginUrl, /\/wp-login\.php/, 'Authorize redirect must target WordPress login.');

  const loginPage = await request(loginUrl, { jar });
  assert.equal(loginPage.status, 200, 'WordPress login page must load.');
  const login = new URLSearchParams({ log: adminUser, pwd: adminPassword, 'wp-submit': 'Log In', redirect_to: authorizeUrl, testcookie: '1' });
  const loggedIn = await request(loginUrl, { method: 'POST', jar, headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: login.toString() });
  assert.equal(loggedIn.status, 302, 'Disposable admin login must redirect back to authorization.');

  const consent = await request(authorizeUrl, { jar });
  assert.equal(consent.status, 200, 'Authorize endpoint must render consent after login.');
  assert.match(responseHeader(consent, 'cache-control') || '', /no-store/, 'Consent response must not be cacheable.');
  assert.match(consent.body, /mcp_oauth_consent_nonce/, 'Consent form must contain its server-issued nonce.');
  const action = /<form\b[^>]*\baction="([^"]+)"/i.exec(consent.body)?.[1];
  assert.ok(action, 'Consent form must self-post to the authorization endpoint.');
  const form = parseInputs(consent.body);
  form.set('mcp_oauth_decision', 'authorize');
  const approved = await request(new URL(action, siteUrl).toString(), { method: 'POST', jar, headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: form.toString() });
  assert.equal(approved.status, 302, 'Approved consent must redirect to the bridge loopback callback.');
  const callback = responseHeader(approved, 'location');
  assert.match(callback || '', /^http:\/\/127\.0\.0\.1:\d+\//, 'Consent must redirect to the registered loopback URI.');
  await request(callback, { jar });
}

async function verifyInteractiveGrantReplay(result) {
  const requestBody = new URLSearchParams({
    grant_type: 'refresh_token', refresh_token: result.tokens.refresh_token, client_id: result.clientId,
  }).toString();
  const first = await request(result.asMetadata.token_endpoint, {
    method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: requestBody,
  });
  const firstPair = JSON.parse(first.body);
  assert.equal(first.status, 200, 'Interactive grant must refresh successfully before the fault scenario.');
  const replay = await request(result.asMetadata.token_endpoint, {
    method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: requestBody,
  });
  const replayPair = JSON.parse(replay.body);
  assert.equal(replay.status, 200, 'Interactive grant replay inside the grace window must return 200.');
  assert.equal(replayPair.access_token, firstPair.access_token, 'Interactive grant replay must return the committed access token.');
  assert.equal(replayPair.refresh_token, firstPair.refresh_token, 'Interactive grant replay must return the committed refresh token.');
}

function addSeconds(start, seconds) {
  return new Date(start + seconds * 1000).toISOString();
}

function startWorker(args) {
  const child = spawn(process.execPath, ['/harness/refresh-worker.js', ...args], {
    stdio: ['ignore', 'pipe', 'ignore'],
  });
  const completed = new Promise((resolve, reject) => {
    let output = '';
    child.stdout.on('data', (chunk) => { output += chunk; });
    child.on('error', reject);
    child.on('close', (code, signal) => {
      let result = null;
      try { result = JSON.parse(output.trim()); } catch {}
      resolve({ code, signal, result });
    });
  });
  return { child, completed };
}

async function closeServer(server) {
  await new Promise((resolve) => server.close(() => resolve()));
}

/*
 * A real server rotation whose first successful response is dropped after the
 * server has committed it. Worker one is then stopped to model process loss;
 * worker two proves the live lock is not stolen; a fresh process retries in
 * the server grace window and publishes the complete prepared pair.
 */
async function verifyDroppedResponseRecovery(result) {
  const workDir = process.env.OAUTH_RENEWAL_WORK_DIR;
  assert.ok(workDir, 'Missing disposable work directory.');
  const secretRoot = `${workDir}/cross-process-secrets`;
  const stateRoot = `${workDir}/cross-process-state`;
  const configPath = `${workDir}/wp-sites.json`;
  const siteId = 'integration';
  const start = Date.now();
  const identity = crypto.randomBytes(32).toString('hex');
  const config = {
    schema_version: 2,
    defaultSite: siteId,
    sites: {
      [siteId]: {
        url: siteUrl,
        auth_status: 'active',
        auth: { method: 'oauth', client_id: result.clientId, credential_identity: identity },
      },
    },
  };
  await fs.writeFile(configPath, JSON.stringify(config), { mode: 0o600 });
  const store = new FileSecretStore(secretRoot);
  const coordinator = new CredentialCoordinator({ secretStore: store, configPath, siteId, deps: { stateRoot } });
  const initialPair = await coordinator.preparePair({
    credentialIdentity: identity,
    auth: { credential_pair_slot: 'b' },
    tokens: { access_token: result.tokens.access_token, refresh_token: result.tokens.refresh_token },
    accessTokenExpiresAt: addSeconds(start, result.tokens.expires_in),
    refreshTokenExpiresAt: addSeconds(start, result.tokens.refresh_token_timeout),
    authorizationExpiresAt: addSeconds(start, result.tokens.authorization_expires_in),
  });
  Object.assign(config.sites[siteId].auth, initialPair, {
    refresh_expiry_source: 'authoritative',
  });
  await fs.writeFile(configPath, JSON.stringify(config), { mode: 0o600 });

  let requestCount = 0;
  let firstResponseStatus = null;
  let secondResponseStatus = null;
  let firstResponseAt = null;
  let firstWorker;
  let parallelResult;
  let firstCommitted;
  let rejectFirstCommitted;
  const firstCommittedPromise = new Promise((resolve, reject) => {
    firstCommitted = resolve;
    rejectFirstCommitted = reject;
  });
  const proxy = http.createServer((clientRequest, clientResponse) => {
    const upstream = http.request({
      hostname: '127.0.0.1', port: 80, method: clientRequest.method,
      path: clientRequest.url, headers: clientRequest.headers,
    }, (upstreamResponse) => {
      const chunks = [];
      upstreamResponse.on('data', (chunk) => chunks.push(chunk));
      upstreamResponse.on('end', async () => {
        requestCount++;
        if (requestCount === 1) {
          try {
            firstResponseStatus = upstreamResponse.statusCode || null;
            firstResponseAt = Date.now();
            // The response is fully received before this point: the provider
            // has committed the rotated family, but the bridge has not seen it.
            const second = startWorker(workerArgs());
            parallelResult = await second.completed;
            firstWorker.child.kill('SIGKILL');
            firstCommitted();
          } catch (error) {
            rejectFirstCommitted(error);
          } finally {
            clientResponse.destroy();
          }
          return;
        }
        secondResponseStatus = upstreamResponse.statusCode || null;
        clientResponse.writeHead(upstreamResponse.statusCode || 502, upstreamResponse.headers);
        clientResponse.end(Buffer.concat(chunks));
      });
    });
    upstream.on('error', (error) => {
      rejectFirstCommitted(error);
      clientResponse.destroy();
    });
    clientRequest.pipe(upstream);
  });
  await new Promise((resolve) => proxy.listen(0, '127.0.0.1', resolve));
  const address = proxy.address();
  assert.ok(address && typeof address !== 'string', 'Fault proxy must bind a loopback port.');
  const discoveredTokenPath = new URL(result.asMetadata.token_endpoint).pathname;
  assert.match(discoveredTokenPath, /^\/wp-json\//, 'Discovery must provide a WordPress token endpoint path.');
  const tokenEndpoint = `http://127.0.0.1:${address.port}${discoveredTokenPath}`;
  const workerArgs = (mode = 'force') => [configPath, secretRoot, stateRoot, tokenEndpoint, siteId, mode, result.prMetadata.resource];

  try {
    firstWorker = startWorker(workerArgs());
    await Promise.race([
      firstCommittedPromise,
      firstWorker.completed.then((outcome) => {
        throw new Error(`First refresh worker ended before its committed response was dropped (${outcome.code || outcome.signal || 'unknown'}:${outcome.result && outcome.result.code || 'unknown'}:${outcome.result && outcome.result.message || 'unknown'}).`);
      }),
    ]);
    const firstResult = await firstWorker.completed;
    assert.equal(firstResult.signal, 'SIGKILL', 'Worker one must be stopped after the committed response is dropped.');
    assert.equal(parallelResult.code, 1, 'Concurrent worker must fail closed while the first process owns the credential lock.');
    assert.ok(
      ['credential_operation_busy', 'reauth_in_progress'].includes(parallelResult.result && parallelResult.result.code),
      'Concurrent worker must surface a typed operation-exclusion code.'
    );
    assert.equal(requestCount, 1, 'Concurrent worker must not send a second token request.');
    assert.equal(firstResponseStatus, 200, 'The response dropped after the first worker must be a committed 200 token response.');
    const restarted = startWorker(workerArgs());
    const restartResult = await restarted.completed;
    const elapsedMs = firstResponseAt === null ? -1 : Date.now() - firstResponseAt;
    assert.equal(restartResult.code, 0, `Fresh worker must recover and refresh from the server grace window (${restartResult.result && restartResult.result.code || 'unknown'}; HTTP ${secondResponseStatus || 'none'}; ${elapsedMs}ms after first response).`);
    assert.equal(restartResult.result && restartResult.result.kind, 'success');
    assert.equal(restartResult.result && restartResult.result.refreshed, true);
    assert.equal(requestCount, 2, 'Only the initial and recovered refresh requests may reach the real token endpoint.');
    const finalConfig = JSON.parse(await fs.readFile(configPath, 'utf8'));
    const finalAuth = finalConfig.sites[siteId].auth;
    assert.equal(finalAuth.refresh_attempt, undefined, 'Recovered pair must clear its durable unknown-outcome marker.');
    assert.notEqual(finalAuth.credential_generation, initialPair.credential_generation, 'Recovered pair must advance the generation.');
    assert.equal(finalAuth.refresh_expiry_source, 'authoritative');
    const recoveredGeneration = finalAuth.credential_generation;

    // A persisted due point, not forceRefresh, drives normal automatic renewal.
    finalAuth.next_refresh_at = new Date(Date.now() - 1_000).toISOString();
    await fs.writeFile(configPath, JSON.stringify(finalConfig), { mode: 0o600 });
    const ordinaryRenewal = await startWorker(workerArgs('ordinary')).completed;
    assert.equal(ordinaryRenewal.code, 0, 'Ordinary due renewal must complete without forceRefresh.');
    assert.equal(ordinaryRenewal.result && ordinaryRenewal.result.refreshed, true, 'Ordinary due renewal must refresh the access token.');
    assert.equal(ordinaryRenewal.result && ordinaryRenewal.result.authenticatedMcp, true, 'Ordinary due renewal must authenticate an MCP request.');
    assert.equal(requestCount, 3, 'Ordinary due renewal must send exactly one additional token request.');
    const ordinaryConfig = JSON.parse(await fs.readFile(configPath, 'utf8'));
    const ordinaryAuth = ordinaryConfig.sites[siteId].auth;
    assert.notEqual(ordinaryAuth.credential_generation, recoveredGeneration, 'Ordinary due renewal must publish a new generation.');
    assert.equal(ordinaryAuth.refresh_attempt, undefined, 'Ordinary due renewal must clear its marker.');

    const ordinaryReuse = await startWorker(workerArgs('ordinary')).completed;
    assert.equal(ordinaryReuse.code, 0, 'Ordinary request after renewal must complete.');
    assert.equal(ordinaryReuse.result && ordinaryReuse.result.refreshed, false, 'Ordinary request after renewal must reuse the accepted generation.');
    assert.equal(ordinaryReuse.result && ordinaryReuse.result.authenticatedMcp, true, 'Reused ordinary generation must authenticate an MCP request.');
    assert.equal(ordinaryReuse.result && ordinaryReuse.result.generation, ordinaryRenewal.result && ordinaryRenewal.result.generation, 'Ordinary reuse must retain the accepted generation.');
    assert.equal(requestCount, 3, 'Ordinary request after renewal must not send another token request.');
  } finally {
    await closeServer(proxy);
  }
}

async function main() {
  const newClient = () => new OAuthClient({
    siteUrl,
    clientName: 'OAuth renewal integration bridge',
    softwareVersion: 'integration',
    identityProvider: new FreshEachTimeIdentityProvider(),
    allowInsecure: true,
    loopbackTimeoutMs: 20_000,
    deps: { openBrowser: completeConsent },
  });
  const result = await newClient().run();
  assert.equal(typeof result.tokens.access_token, 'string');
  assert.equal(typeof result.tokens.refresh_token, 'string');
  assert.equal(typeof result.clientId, 'string');
  assert.equal(typeof result.tokens.refresh_token_timeout, 'number');
  assert.equal(typeof result.tokens.authorization_expires_in, 'number');

  await verifyInteractiveGrantReplay(result);
  const recoveryResult = await newClient().run();
  await verifyDroppedResponseRecovery(recoveryResult);
  process.stdout.write('Headless OAuth login and consent route passed.\n');
}

main().catch((error) => {
  // Never serialize response bodies or token values into test output.
  process.stderr.write(`Headless OAuth integration failed: ${error.message}\n`);
  process.exitCode = 1;
});
