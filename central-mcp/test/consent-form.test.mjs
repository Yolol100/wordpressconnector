import assert from 'node:assert/strict';
import test from 'node:test';
import {readConsentForm} from '../auth/src/consent-form.mjs';

const mime = 'application/x-www-form-urlencoded';
const request = (body, headers = {}) => new Request('https://fixture.example/authorize', {
  method: 'POST', headers: {'content-type': mime, ...headers}, body, duplex: 'half',
});
const parse = (body, headers) => readConsentForm(request(body, headers));
const prefix = 'handle=';
const suffix = '&decision=approve';
const exact = prefix + 'a'.repeat(4096 - prefix.length - suffix.length) + suffix;

test('consent accepts only one handle and one supported decision', async () => {
  assert.deepEqual(await parse('handle=opaque%2Bvalue&decision=approve'), {status:200,handle:'opaque+value',decision:'approve'});
  assert.deepEqual(await parse('decision=deny&handle=fixture', {'content-type':mime+'; charset=UTF-8'}), {status:200,handle:'fixture',decision:'deny'});
  for (const body of [
    'handle=a&decision=approve&decision=deny',
    'handle=a&handle=b&decision=approve',
    'handle=a&decision=approve&extra=x',
    'handle=&decision=approve', 'handle=a', 'decision=deny',
    'handle=a&decision=maybe', 'handle=a&decision=',
  ]) assert.deepEqual(await parse(body), {status:400});
});

test('actual received bytes enforce the exact limit even without or with a false length header', async () => {
  assert.equal((await parse(exact)).status, 200);
  assert.equal((await parse(exact, {'content-length':'4096'})).status, 200);
  assert.deepEqual(await parse(exact+'x'), {status:413});
  assert.deepEqual(await parse(exact+'x', {'content-length':'1'}), {status:413});
  assert.deepEqual(await parse('handle=a&decision=approve', {'content-length':'4097'}), {status:413});
  assert.deepEqual(await parse('handle=a&decision=approve', {'content-length':'1'}), {status:400});
  assert.deepEqual(await parse('handle=a&decision=approve', {'content-length':'invalid'}), {status:400});
  assert.deepEqual(await parse('handle='+'é'.repeat(2048)+suffix), {status:413});
});

test('fetch metadata restrictions are opt-in for management consent only', async () => {
  const body = 'handle=fixture&decision=approve';
  const sameOrigin = {'sec-fetch-site':'same-origin','sec-fetch-mode':'navigate'};
  const crossSite = {'sec-fetch-site':'cross-site','sec-fetch-mode':'navigate'};
  assert.equal((await readConsentForm(request(body, sameOrigin))).status, 200);
  assert.equal((await readConsentForm(request(body, sameOrigin), {allowSameOriginNavigation:true})).status, 200);
  assert.deepEqual(await readConsentForm(request(body, crossSite), {allowSameOriginNavigation:true}), {status:403});
});

test('oversized streamed body is cancelled immediately', async () => {
  let cancelled = false;
  const stream = new ReadableStream({
    start(controller) {
      controller.enqueue(new Uint8Array(2048));
      controller.enqueue(new Uint8Array(2049));
    },
    cancel() { cancelled = true; },
  });
  assert.deepEqual(await parse(stream), {status:413});
  assert.equal(cancelled, true);
});

test('consent rejects malformed content type, method and invalid UTF-8', async () => {
  assert.deepEqual(await parse('handle=a&decision=deny', {'content-type':mime+'-invalid'}), {status:415});
  assert.deepEqual(await readConsentForm(new Request('https://fixture.example/authorize')), {status:405});
  assert.deepEqual(await parse(new Uint8Array([255, 254])), {status:400});
  assert.deepEqual(await parse(null), {status:400});
});
