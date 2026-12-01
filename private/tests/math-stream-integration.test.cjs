const assert=require('node:assert/strict');const fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const root=process.env.PRIVATE_AI_ASSET_ROOT || (require('node:path').resolve(__dirname, '../../web/assets') + '/');
const boot={csrf:'test-csrf',models:['test-model'],default_model:'test-model',reasoning_efforts:['low','medium'],default_reasoning_effort:'medium',max_attachments:4,max_file_mb:12};
const ids=['chat-list','conversation-inner','conversation','current-title','pending-files','status-note','drop-zone','sidebar','mobile-shade','toast'];
const html='<!doctype html><body data-page="chat"><script id="app-config" type="application/json">'+JSON.stringify(boot)+'</script>'+ids.map(id=>'<div id="'+id+'"></div>').join('')+'<select id="model-select"></select><select id="reasoning-select"></select><textarea id="prompt"></textarea><input id="file-input" type="file">'+['attach','send','menu-button','new-chat','logout'].map(id=>'<button id="'+id+'"></button>').join('')+'</body>';
const dom=new JSDOM(html,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true});const w=dom.window;
const chatCss=w.document.createElement('style');chatCss.textContent=fs.readFileSync(root+'app.css','utf8');w.document.head.append(chatCss);
const frames=[];w.requestAnimationFrame=callback=>{frames.push(callback);return frames.length;};
const id='a'.repeat(32);const answer='## GPIO\n\n**寄存器**\n\n```c\nGPIO1 = 1;\n```'+'\n\n公式：\\(v=\\frac{d}{t}\\)';let created=false,sent=false,complete;
w.TextDecoder=TextDecoder;w.TextEncoder=TextEncoder;
w.fetch=async(url,options={})=>{
  const data=options.body?JSON.parse(options.body):null;
  if(url==='api/chats.php'&&data?.action==='create'){created=true;return Response.json({ok:true,chat:{id,title:'test'}});}
  if(url==='api/chats.php')return Response.json({ok:true,chats:created?[{id,title:'test'}]:[]});
  if(url==='api/stream.php'){
    sent=true;assert.equal(data.reasoning_effort,'medium');assert.equal(data.text,'test');
    const stream=new ReadableStream({start(c){c.enqueue(new TextEncoder().encode('event: start\ndata: {}\n\n'));for(const character of answer)c.enqueue(new TextEncoder().encode('event: delta\ndata: '+JSON.stringify({text:character})+'\n\n'));complete=()=>{c.enqueue(new TextEncoder().encode('event: done\ndata: {"status":"completed"}\n\n'));c.close();};}});
    return new Response(stream,{headers:{'Content-Type':'text/event-stream'}});
  }
  if(url.startsWith('api/messages.php'))return Response.json({ok:true,messages:[{role:'user',content:'test'},{role:'assistant',content:answer,artifacts:[{id:'b'.repeat(32),filename:'result.md',size_bytes:100}]}]});
  throw Error('Unexpected test URL '+url);
};

  require('./fixtures/jobs-from-stream.cjs')(w);
for(const file of ['markdown-it.min.js','purify.min.js','texmath.js','katex.min.js','message-view.js','tool-view.js','sse-client.js','app.js'])if(fs.existsSync(root+file))w.eval(fs.readFileSync(root+file,'utf8'));
(async()=>{
  await new Promise(r=>setTimeout(r,0));w.document.getElementById('prompt').value='test';w.document.getElementById('send').click();
  const liveDeadline=Date.now()+2000;
  while(!w.document.querySelector('.assistant math mfrac')){if(Date.now()>liveDeadline)throw Error('Streaming formula did not render');await new Promise(r=>setTimeout(r,10));}
  assert.ok(w.document.getElementById('send').classList.contains('stop-mode'),'Formula is visible before the streaming reply completes');
  complete();
  const deadline=Date.now()+2000;while(!w.document.querySelector('.assistant .code-frame')||w.document.getElementById('send').classList.contains('stop-mode')){if(Date.now()>deadline)throw Error('Stream rendering timed out');await new Promise(r=>setTimeout(r,10));}
  assert.ok(sent);assert.equal(w.document.querySelector('.assistant strong').textContent,'寄存器');
  assert.ok(w.document.querySelector('.assistant math mfrac'),'A formula survives actual SSE streaming and message reload');
  assert.equal(w.document.querySelector('.assistant code').textContent,'GPIO1 = 1;\n');
  assert.equal(w.document.querySelector('.assistant .artifact-card')?.getAttribute('href'),'api/download.php?id='+'b'.repeat(32),'Generated artifacts survive message reload');
  assert.equal(w.getComputedStyle(w.document.querySelector('.message.user')).justifyContent,'flex-end','User message row aligns to the right');
  assert.equal(w.getComputedStyle(w.document.querySelector('.message.user .message-avatar')).order,'2','User avatar sits at the right edge');
  assert.equal(w.getComputedStyle(w.document.querySelector('.message.assistant')).justifyContent,'flex-start','Assistant message remains on the left');
  assert.ok(w.document.getElementById('status-note').textContent.startsWith('首字 '));assert.equal(w.document.getElementById('send').disabled,false);
  const conversation=w.document.getElementById('conversation');Object.defineProperties(conversation,{scrollHeight:{value:2000},clientHeight:{value:500}});
  conversation.scrollTop=400;conversation.dispatchEvent(new w.Event('scroll'));for(const frame of frames)frame();
  assert.equal(conversation.scrollTop,400,'queued paint must respect user scrolling up before the frame runs');
  console.log('PASS math through SSE streaming and completion reload');w.close();
})().catch(e=>{console.error(e);w.close();process.exitCode=1;});
