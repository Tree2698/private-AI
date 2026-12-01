const assert=require('node:assert/strict'),fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const root=process.env.PRIVATE_AI_ASSET_ROOT||require('node:path').resolve(__dirname, '../../web/assets') + '/';
const boot={csrf:'test-csrf',user:{id:'1'.repeat(32)},models:['test'],default_model:'test',max_attachments:4,max_file_mb:48};
const ids=['chat-list','conversation-inner','conversation','current-title','pending-files','status-note','drop-zone','sidebar','mobile-shade','toast'];
const html='<body data-page="chat"><script id="app-config" type="application/json">'+JSON.stringify(boot)+'</script><div id="app">'+ids.map(id=>'<div id="'+id+'"></div>').join('')+'<select id="model-select"></select><select id="reasoning-select"></select><textarea id="prompt"></textarea><input id="file-input" type="file">'+['attach','send','menu-button','new-chat','logout'].map(id=>'<button id="'+id+'"></button>').join('')+'</div></body>';
const dom=new JSDOM(html,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true}),w=dom.window;
let transfers=[];
w.fetch=async(url,options={})=>Response.json(url==='api/chats.php'&&options.method==='POST'?{ok:true,chat:{id:'a'.repeat(32),title:'新对话'}}:{ok:true,chats:[]});
w.XMLHttpRequest=class{
  constructor(){this.upload={};this.headers={};transfers.push(this);}
  open(method,url){this.method=method;this.url=url;}
  setRequestHeader(k,v){this.headers[k]=v;}
  send(body){this.body=body;}
};
for(const f of ['message-view.js','tool-view.js','sse-client.js','app.js'])w.eval(fs.readFileSync(root+f,'utf8'));
const delay=()=>new Promise(r=>setTimeout(r,10));
function drop(name,size){const file=new w.File(['x'],name,{type:'text/plain'});Object.defineProperty(file,'size',{value:size});const e=new w.Event('drop',{bubbles:true,cancelable:true});Object.defineProperty(e,'dataTransfer',{value:{files:[file]}});w.document.getElementById('drop-zone').dispatchEvent(e);}
(async()=>{
  await delay();drop('<report>.docx',1024);await delay();
  assert.equal(transfers.length,1,'A small file must start uploading directly');
  const xhr=transfers[0];assert.equal(xhr.headers['X-CSRF-Token'],'test-csrf');assert.equal(xhr.headers['X-Account-Id'],boot.user.id);
  assert.equal(xhr.url,'api/upload.php');assert.equal(xhr.method,'POST');
  xhr.upload.onprogress({lengthComputable:true,loaded:24,total:48});
  const progress=w.document.querySelector('progress');assert.ok(progress,'Show attachment upload progress');assert.equal(progress.value,50);
  assert.ok(w.document.getElementById('pending-files').textContent.includes('<report>.docx'),'Filename is plain text');
  assert.equal(w.document.querySelector('report'),null);
  xhr.upload.onload();assert.match(w.document.getElementById('pending-files').textContent,/解析|处理/,'After transmission, show processing status');
  xhr.status=200;xhr.responseText=JSON.stringify({ok:true,file:{id:'b'.repeat(32),filename:'<report>.docx',mime:'application/octet-stream'}});xhr.onload();await delay();
  assert.equal(w.document.querySelector('progress'),null,'Clear the progress after completion');
  assert.ok(w.document.querySelector('.pending-item button'),'Uploaded file remains removable');
  drop('too-large.txt',48*1024*1024+1);await delay();assert.equal(transfers.length,1,'A file over 48 MB is rejected locally');
  drop('failure.txt',1);await delay();transfers[1].onerror();await delay();
  assert.equal(w.document.querySelector('progress'),null,'Failed uploads remove stale progress');
  assert.equal(w.document.getElementById('file-input').disabled,false,'Failure unlocks the composer');
  console.log('PASS upload progress, parsing status, 48 MB boundary, credentials, safe filename and network recovery');w.close();
})().catch(e=>{console.error(e);w.close();process.exitCode=1;});
