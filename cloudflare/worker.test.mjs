import test from 'node:test';
import assert from 'node:assert/strict';
import worker from './worker.mjs';
test('assets and unconfigured API are distinct',async()=>{const env={ASSETS:{fetch:()=>new Response('asset')}};assert.equal(await (await worker.fetch(new Request('https://store.example/'),env)).text(),'asset');assert.equal((await worker.fetch(new Request('https://store.example/api.php?action=catalog'),env)).status,503)});
test('reject cross-origin writes',async()=>{assert.equal((await worker.fetch(new Request('https://store.example/api.php?action=place',{method:'POST',headers:{origin:'https://other.example','x-thugil-request':'1','content-type':'application/json'},body:'{}'}),{THUGIL_PROXY_SECRET:'test'})).status,403)});
