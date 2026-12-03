// The sign-in page of the MCP entrance of Mercurius: makes or reads a P-256 key in this browser, shows its
// fingerprint, signs the sign-in and sends only the public key and the signature. The private key stays here.
// spec: brief/network.md#как-устроен-вход-mcp
(() => {
  'use strict';
  const data = JSON.parse(document.getElementById('login').textContent || '{}');
  const $ = (id) => document.getElementById(id);
  const status = $('status');
  const texts = data.texts || {};
  const ALGORITHM = { name: 'ECDSA', namedCurve: 'P-256' };
  let key = null; // { privateKey, spki, pkcs8 }

  const say = (text, error) => {
    status.textContent = text;
    status.className = error ? 'error' : '';
    status.hidden = false;
  };
  if (!data.nonce) {
    return;
  }
  if (!window.crypto || !window.crypto.subtle) {
    say(texts.no_crypto, true);
    return;
  }

  const base64 = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer)));
  const unbase64 = (text) => Uint8Array.from(atob(text), (c) => c.charCodeAt(0));
  const pem = (label, buffer) => `-----BEGIN ${label}-----\n${base64(buffer).replace(/.{1,64}/g, '$&\n')}-----END ${label}-----\n`;

  const use = async (privateKey, pkcs8) => {
    // the public part of a private key: through JWK without "d"
    const jwk = await crypto.subtle.exportKey('jwk', privateKey);
    const publicKey = await crypto.subtle.importKey('jwk', { kty: jwk.kty, crv: jwk.crv, x: jwk.x, y: jwk.y, ext: true }, ALGORITHM, true, ['verify']);
    const spki = await crypto.subtle.exportKey('spki', publicKey);
    const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', spki));
    key = { privateKey, spki, pkcs8 };
    $('fingerprint').textContent = 'SHA256:' + Array.from(hash, (b) => b.toString(16).padStart(2, '0')).join('');
    $('key-info').hidden = false;
    $('sign-in').disabled = false;
  };

  $('key-new').addEventListener('click', async () => {
    try {
      const pair = await crypto.subtle.generateKey(ALGORITHM, true, ['sign', 'verify']);
      await use(pair.privateKey, await crypto.subtle.exportKey('pkcs8', pair.privateKey));
    } catch (e) {
      say(texts.no_crypto, true);
    }
  });

  $('key-file').addEventListener('change', async (event) => {
    const file = event.target.files && event.target.files[0];
    if (!file) {
      return;
    }
    try {
      const text = await file.text();
      const body = text.replace(/-----[^-]+-----|\s+/g, '');
      const pkcs8 = unbase64(body).buffer;
      await use(await crypto.subtle.importKey('pkcs8', pkcs8, ALGORITHM, true, ['sign']), pkcs8);
    } catch (e) {
      say(texts['error.bad_key'], true);
    }
  });

  $('key-save').addEventListener('click', () => {
    if (!key) {
      return;
    }
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([pem('PRIVATE KEY', key.pkcs8)], { type: 'application/x-pem-file' }));
    link.download = 'mercurius-mcp-key.pem';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  });

  const follow = async (response) => {
    let answer = {};
    try {
      answer = await response.json();
    } catch (e) {
      answer = { error: 'bad_request', message: texts['error.bad_request'] };
    }
    if (answer.redirect) {
      say(texts.done, false);
      window.location.assign(answer.redirect);
      return;
    }
    if (answer.wait) {
      say(texts.wait, false);
      setTimeout(async () => follow(await fetch('/mcp/login/state?nonce=' + encodeURIComponent(data.nonce), { cache: 'no-store' })), 3000);
      return;
    }
    say(answer.message || texts['error.bad_request'], true);
    $('sign-in').disabled = false;
  };

  $('form').addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!key) {
      return;
    }
    $('sign-in').disabled = true;
    const signed = `a2a-mcp-login\n${data.nonce}\n${data.base}\n${data.client}`;
    // WebCrypto gives ECDSA as r||s; the server turns it into DER
    const signature = await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, key.privateKey, new TextEncoder().encode(signed));
    try {
      await follow(await fetch('/mcp/login', {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        cache: 'no-store',
        body: JSON.stringify({ nonce: data.nonce, token: $('token').value, key: base64(key.spki), signature: base64(signature), name: $('name').value }),
      }));
    } catch (e) {
      say(texts['error.bad_request'], true);
      $('sign-in').disabled = false;
    }
  });
})();
