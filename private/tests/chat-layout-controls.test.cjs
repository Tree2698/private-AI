const assert=require('node:assert/strict'),fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const root=process.env.PRIVATE_AI_ASSET_ROOT||require('node:path').resolve(__dirname, '../../web/assets') + '/';
const boot={csrf:'fixture',models:['test'],default_model:'test',reasoning_efforts:['low'],default_reasoning_effort:'low',max_attachments:4,max_file_mb:48};
const ids=['chat-list','conversation-inner','conversation','current-title','pending-files','status-note','drop-zone','sidebar','mobile-shade','toast'];
const html='<body data-page="chat"><script id="app-config" type="application/json">'+JSON.stringify(boot)+'</script><div id="app" class="app-layout">'+ids.map(id=>'<div id="'+id+'"></div>').join('')+'<input id="chat-search"><select id="model-select"></select><select id="reasoning-select"></select><textarea id="prompt"></textarea><input id="file-input" type="file">'+['attach','send','menu-button','sidebar-collapse','new-chat','logout'].map(id=>'<button id="'+id+'"></button>').join('')+'</div></body>';
const dom=new JSDOM(html,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true}),w=dom.window;
w.requestAnimationFrame=fn=>setTimeout(fn,0);w.fetch=async (url,options={})=>{
  if(url==='api/chats.php'&&options.method==='POST')return Response.json({ok:true,chat:{id:'c'.repeat(32),title:'新对话'}});
  if(url==='api/chats.php')return Response.json({ok:true,chats:[{id:'a'.repeat(32),title:'嵌入式设计'},{id:'b'.repeat(32),title:'经济学笔记'}]});
  if(url==='api/upload.php')return Response.json({ok:true,file:{id:'d'.repeat(32),filename:'图文.docx',input_mode:'docx_vision',visual_count:2}});
  throw Error('Unexpected fixture URL');
};
w.XMLHttpRequest=class{
  constructor(){this.upload={};}
  open(method,url){this.method=method;this.url=url;}
  setRequestHeader(){}
  async send(body){const response=await w.fetch(this.url,{method:this.method,body});this.status=response.status;this.responseText=await response.text();this.onload();}
};
for(const f of ['markdown-it.min.js','purify.min.js','message-view.js','tool-view.js','sse-client.js','app.js'])w.eval(fs.readFileSync(root+f,'utf8'));
(async()=>{
  await new Promise(r=>setTimeout(r,0));
  assert.equal(w.document.querySelectorAll('.chat-switch').length,2);
  const search=w.document.getElementById('chat-search');search.value='经济';search.dispatchEvent(new w.Event('input',{bubbles:true}));
  assert.equal(w.document.querySelectorAll('.chat-switch').length,1,'Search filters actual conversation titles');
  assert.equal(w.document.querySelector('.chat-switch').textContent,'经济学笔记');
  search.value='';search.dispatchEvent(new w.Event('input',{bubbles:true}));
  const input=w.document.getElementById('file-input');
  Object.defineProperty(input,'files',{value:[new w.File(['fixture'],'图文.docx')],configurable:true});
  input.dispatchEvent(new w.Event('change',{bubbles:true}));
  const deadline=Date.now()+1500;
  while(!w.document.getElementById('pending-files').textContent.includes('2 张图片')){
    if(Date.now()>deadline)throw Error('Word picture count was not shown after upload');
    await new Promise(r=>setTimeout(r,10));
  }
  const app=w.document.getElementById('app');w.document.getElementById('menu-button').click();
  assert.ok(app.classList.contains('sidebar-collapsed'),'Desktop sidebar can collapse');
  assert.equal(w.document.getElementById('sidebar').getAttribute('aria-hidden'),'true','Collapsed sidebar is hidden from assistive technology');
  w.document.getElementById('menu-button').click();assert.ok(!app.classList.contains('sidebar-collapsed'),'Desktop sidebar can reopen');
  assert.equal(w.document.getElementById('sidebar').getAttribute('aria-hidden'),'false','Reopened sidebar is accessible');
  Object.defineProperty(w,'innerWidth',{value:390,configurable:true});w.document.getElementById('menu-button').click();
  assert.ok(w.document.getElementById('sidebar').classList.contains('open'),'Mobile sidebar opens as an overlay');
  w.document.getElementById('mobile-shade').click();assert.ok(!w.document.getElementById('sidebar').classList.contains('open'),'Mobile backdrop closes the sidebar');
  console.log('PASS conversation title search and responsive sidebar controls');w.close();
})().catch(e=>{console.error(e);w.close();process.exitCode=1});
