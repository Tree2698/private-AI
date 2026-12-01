const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const context={window:{},TextDecoder};
vm.runInNewContext(fs.readFileSync(require('node:path').resolve(__dirname,'../../web/assets/sse-client.js'),'utf8'),context);
const encoder=new TextEncoder();
const raw=': heartbeat\r\nevent: start\r\ndata: {"request_id":"abc"}\r\n\r\nevent: delta\ndata: {"text":"你好🌍"}\n\nevent: done\ndata: {"status":"completed"}\n\n';
const bytes=encoder.encode(raw);
async function run(){
  const chunks=Array.from(bytes,b=>Uint8Array.of(b));
  let index=0;
  const reader={async read(){return index<chunks.length?{done:false,value:chunks[index++]}:{done:true};},releaseLock(){}};
  const events=[];
  await context.window.SseClient.consume({body:{getReader(){return reader}}},(name,data)=>events.push({name,data}));
  assert.deepEqual(events.map(e=>e.name),['start','delta','done']);
  assert.equal(events[1].data.text,'你好🌍');
  assert.equal(events[2].data.status,'completed');
  const incomplete={body:{getReader(){return{read:async()=>({done:true}),releaseLock(){}}}}};
  await assert.rejects(()=>context.window.SseClient.consume(incomplete,()=>{}),/提前断开/);
  console.log('sse-client.test: OK');
}
run().catch(e=>{console.error(e);process.exit(1);});
