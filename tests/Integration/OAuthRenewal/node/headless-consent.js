'use strict';

/*
 * Real bridge / real WordPress headless HTTP consent flow.
 * This follows the server-rendered, JavaScript-free login and consent form
 * with a cookie jar and lets the bridge loopback listener receive the redirect.
 * It is protocol/route coverage, not visual-browser rendering coverage.
 */

const assert = require('node:assert/strict');
const http = require('node:http');
const https = require('node:https');
const { URL, URLSearchParams } = require('node:url');

const bridgeRoot = '/bridge';
const { OAuthClient } = require(`${bridgeRoot}/lib/auth/oauth-client`);
const { FreshEachTimeIdentityProvider } = require(`${bridgeRoot}/lib/auth/fresh-each-time-identity`);
const { TokenManager, SECRET_SERVICE } = require(`${bridgeRoot}/lib/auth/token-manager`);
const { MemorySecretStore } = require(`${bridgeRoot}/lib/auth/memory-secret-store`);
const { makeRef } = require(`${bridgeRoot}/lib/auth/secret-store`);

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

async function main() {
  const client = new OAuthClient({
    siteUrl,
    clientName: 'OAuth renewal integration bridge',
    softwareVersion: 'integration',
    identityProvider: new FreshEachTimeIdentityProvider(),
    allowInsecure: true,
    loopbackTimeoutMs: 20_000,
    deps: { openBrowser: completeConsent },
  });
  const result = await client.run();
  assert.equal(typeof result.tokens.access_token, 'string');
  assert.equal(typeof result.tokens.refresh_token, 'string');
  assert.equal(typeof result.clientId, 'string');
  assert.equal(typeof result.tokens.refresh_token_timeout, 'number');
  assert.equal(typeof result.tokens.authorization_expires_in, 'number');

  // Exercise the bridge's real TokenManager against the real packaged token
  // endpoint. The store is deliberately in-memory: this proves protocol and
  // metadata handling without touching the host Keychain or site config.
  const store = new MemorySecretStore();
  const accessRef = makeRef(SECRET_SERVICE, 'integration/access');
  const refreshRef = makeRef(SECRET_SERVICE, 'integration/refresh');
  await store.set(SECRET_SERVICE, 'integration/access', result.tokens.access_token);
  await store.set(SECRET_SERVICE, 'integration/refresh', result.tokens.refresh_token);
  const start = Date.now();
  const refreshed = await new TokenManager({ secretStore: store, allowInsecure: true }).getAccessToken({
    siteId: 'integration',
    tokenEndpoint: result.asMetadata.token_endpoint,
    clientId: result.clientId,
    accessTokenRef: accessRef,
    refreshTokenRef: refreshRef,
    accessTokenExpiresAt: new Date(start + result.tokens.expires_in * 1000).toISOString(),
    refreshTokenExpiresAt: new Date(start + result.tokens.refresh_token_timeout * 1000).toISOString(),
    authorizationExpiresAt: new Date(start + result.tokens.authorization_expires_in * 1000).toISOString(),
    authStatus: 'active',
  }, { forceRefresh: true });
  assert.equal(refreshed.refreshed, true);
  assert.equal(typeof refreshed.tokens.refresh_token_timeout, 'number');
  assert.equal(typeof refreshed.updatedAuth.refreshTokenExpiresAt, 'string');
  assert.equal(typeof refreshed.updatedAuth.authorizationExpiresAt, 'string');
  assert.equal(refreshed.updatedAuth.refreshExpirySource, 'authoritative');
  process.stdout.write('Headless OAuth login and consent route passed.\n');
}

main().catch((error) => {
  // Never serialize response bodies or token values into test output.
  process.stderr.write(`Headless OAuth integration failed: ${error.message}\n`);
  process.exitCode = 1;
});
