const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const assets=path.resolve(__dirname,'../../web/assets');
const userId='c'.repeat(32),chatId='a'.repeat(32);
const boot={csrf:'test-csrf',user:{id:userId,username:'Tree'},api_configured:true,models:['test'],default_model:'test',reasoning_efforts:['medium'],default_reasoning_effort:'medium',max_attachments:4,max_file_mb:12};
const ids=['chat-list','conversation-inner','conversation','current-title','pending-files','status-note','drop-zone','sidebar','mobile-shade','toast'];
const html='<body data-page="chat"><script id="app-config" type="application/json">'+JSON.stringify(boot)+'</script>'+ids.map(id=>'<div id="'+id+'"></div>').join('')+'<select id="model-select"></select><select id="reasoning-select"></select><textarea id="prompt"></textarea><input id="file-input" type="file">'+['attach','send','menu-button','new-chat','logout'].map(id=>'<button id="'+id+'"></button>').join('')+'</body>';
const dom=new JSDOM(html,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true});
const w=dom.window;w.TextDecoder=TextDecoder;let controller;
const body=new ReadableStream({start(c){controller=c;}});
let created=false;
w.fetch=async(url,options={})=>{
  assert.equal(options.headers['X-Account-Id'],userId,'Requests stay bound to their original account');
  const data=options.body?JSON.parse(options.body):null;
  if(url==='api/chats.php'&&data?.action==='create'){created=true;return Response.json({ok:true,chat:{id:chatId,title:'test'}});}
  if(url==='api/chats.php')return Response.json({ok:true,chats:created?[{id:chatId,title:'test'}]:[]});
  if(url==='api/stream.php')return new Response(body,{headers:{'Content-Type':'text/event-stream'}});
  if(url.startsWith('api/messages.php'))return Response.json({ok:true,messages:[{role:'user',content:'question',context_compressed:true},{role:'assistant',content:'answer'}]});
  throw Error('Unexpected test URL: '+url);
};

  require('./fixtures/jobs-from-stream.cjs')(w);
for(const file of ['markdown-it.min.js','purify.min.js','message-view.js','tool-view.js','sse-client.js','app.js'])w.eval(fs.readFileSync(path.join(assets,file),'utf8'));
const emit=(event,data)=>controller.enqueue(new TextEncoder().encode('event: '+event+'\ndata: '+JSON.stringify(data)+'\n\n'));
async function until(fn,message){const end=Date.now()+2500;while(!fn()){if(Date.now()>end)throw Error(message);await new Promise(r=>setTimeout(r,5));}}
(async()=>{
  await new Promise(r=>setTimeout(r,0));w.document.getElementById('prompt').value='question';w.document.getElementById('send').click();
  await until(()=>w.document.getElementById('send').classList.contains('stop-mode'),'Stream did not start');
  emit('context',{status:'start'});
  await until(()=>w.document.querySelector('.context-notice'),'Compression start notice is missing');
  assert.ok(w.document.querySelector('.context-notice').textContent.includes('正在压缩'));
  emit('context',{status:'done'});
  await until(()=>w.document.querySelector('.context-notice').textContent.includes('已压缩'),'Completion notice is missing');
  emit('delta',{text:'answer'});emit('done',{status:'completed'});controller.close();
  await until(()=>!w.document.getElementById('send').classList.contains('stop-mode'),'Stream did not finish');
  assert.ok(w.document.querySelector('.context-notice')?.textContent.includes('已压缩'),'Notice remains after reloading history');
  assert.equal(w.document.querySelector('.assistant .message-text').textContent.trim(),'answer');
  console.log('PASS compression progress and persistent notice, with account-bound requests');w.close();
})().catch(error=>{console.error(error);w.close();process.exitCode=1;});
