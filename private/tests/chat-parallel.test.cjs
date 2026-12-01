const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {test} = require('node:test');
const {JSDOM} = require('../vendor-js/node_modules/jsdom');
const web = path.resolve(__dirname,'../../web');
const page = fs.readFileSync(path.join(web,'index.php'),'utf8');
const markup = page.slice(page.indexOf('  <div class="app-layout"'),page.lastIndexOf('<?php endif; ?>')).replace(/<\?[\s\S]*?\?>/g,'');
const chats = [{id:'a'.repeat(32),title:'会话一'},{id:'b'.repeat(32),title:'会话二'}];

async function until(condition) {
  for (let attempt=0;attempt<200;attempt++) {
    if (condition()) return;
    await new Promise(resolve=>setTimeout(resolve,10));
  }
  assert.fail('Expected chat state was not rendered');
}

test('streams and stop controls belong to their own chat', async () => {
  const boot={csrf:'fixture',models:['test'],default_model:'test',user:{id:'fixture-account'}};
  const {window}=new JSDOM(`<body data-page="chat"><script id="app-config" type="application/json">${JSON.stringify(boot)}</script>${markup}</body>`,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true});
  const doc=window.document;
  const streams=new Map(), stops=[];
  const messages=new Map(chats.map(chat=>[chat.id,[]]));
  window.TextDecoder=TextDecoder;
  window.fetch=async (url,options={})=>{
    if (url==='api/chats.php') return Response.json({ok:true,chats});
    if (url.startsWith('api/messages.php')) return Response.json({ok:true,messages:messages.get(url.split('=')[1])});
    const data=JSON.parse(options.body);
    if (url==='api/stop.php') {stops.push(data);return Response.json({ok:true});}
    assert.equal(url,'api/stream.php');
    const body=new ReadableStream({start(controller){streams.set(data.chat_id,{data,controller});}});
    return new Response(body,{headers:{'Content-Type':'text/event-stream'}});
  };

  require('./fixtures/jobs-from-stream.cjs')(window);
  for(const file of ['message-view.js','tool-view.js','sse-client.js','app.js']) window.eval(fs.readFileSync(path.join(web,'assets',file),'utf8'));
  const select=index=>[...doc.querySelectorAll('.chat-switch')].find(button=>button.textContent===chats[index].title).click();
  const send=text=>{doc.getElementById('prompt').value=text;doc.getElementById('send').click();};
  const emit=(index,event,data)=>streams.get(chats[index].id).controller.enqueue(new TextEncoder().encode(`event: ${event}\ndata: ${JSON.stringify(data)}\n\n`));
  const chatText=()=>doc.getElementById('conversation-inner').textContent;
  try {
    await until(()=>doc.querySelectorAll('.chat-switch').length===2);
    select(0);
    await until(()=>doc.getElementById('current-title').textContent===chats[0].title);
    await new Promise(resolve=>setTimeout(resolve,5));
    send('第一问');
    await until(()=>streams.size===1);
    select(1);
    await until(()=>doc.getElementById('current-title').textContent===chats[1].title);
    await new Promise(resolve=>setTimeout(resolve,5));
    send('第二问');
    await until(()=>streams.size===2);
    assert.equal(doc.querySelectorAll('.chat-running').length,2);
    emit(0,'delta',{text:'第一个流'});
    emit(1,'delta',{text:'第二个流'});
    await until(()=>chatText().includes('第二个流'));
    assert.ok(!chatText().includes('第一个流'));
    select(0);
    await until(()=>chatText().includes('第一个流'));
    assert.ok(!chatText().includes('第二个流'));
    doc.getElementById('send').click();
    await until(()=>stops.length===1);
    assert.equal(stops[0].chat_id,chats[0].id);
    assert.equal(stops[0].request_id,streams.get(chats[0].id).data.request_id);
    messages.set(chats[1].id,[{role:'assistant',content:'第二个已保存'}]);
    emit(1,'done',{status:'completed'});
    streams.get(chats[1].id).controller.close();
    await until(()=>doc.querySelectorAll('.chat-running').length===1);
    assert.ok(chatText().includes('第一个流'));
    select(1);
    await until(()=>chatText().includes('第二个已保存'));
  } finally {window.close();}
});
