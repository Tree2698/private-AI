const assert=require('node:assert/strict'),fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const root=process.env.PRIVATE_AI_ASSET_ROOT||require('node:path').resolve(__dirname, '../../web/assets') + '/';
const boot={csrf:'fixture',models:['test'],default_model:'test',max_attachments:4,max_file_mb:48};
const ids=['chat-list','conversation-inner','conversation','current-title','pending-files','status-note','drop-zone','sidebar','mobile-shade','toast'];
const html='<body data-page="chat"><script id="app-config" type="application/json">'+JSON.stringify(boot)+'</script><div id="app">'+ids.map(id=>'<div id="'+id+'"></div>').join('')+'<select id="model-select"></select><select id="reasoning-select"></select><textarea id="prompt"></textarea><input id="file-input" type="file">'+['attach','send','menu-button','new-chat','logout'].map(id=>'<button id="'+id+'"></button>').join('')+'</div></body>';
const dom=new JSDOM(html,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true}),w=dom.window;
let transfers=[],actions=[],finishResolve;
w.fetch=async(url,options={})=>{
  if(url==='api/chats.php')return Response.json(options.method==='POST'?{ok:true,chat:{id:'a'.repeat(32),title:'新对话'}}:{ok:true,chats:[]});
  const data=JSON.parse(options.body);actions.push(data);
  if(data.action==='upload_start')return Response.json({ok:true,transfer_id:'b'.repeat(32),chunk_size:2097152});
  if(data.action==='upload_abort')return Response.json({ok:true});
  if(data.action==='upload_finish')return await new Promise(resolve=>{finishResolve=()=>resolve(Response.json({ok:true,file:{id:'c'.repeat(32),filename:'large.docx'}}));});
  throw Error('Unexpected request');
};
w.XMLHttpRequest=class{
  constructor(){this.upload={};transfers.push(this);}
  open(){}setRequestHeader(){}send(body){this.body=body;}
};
for(const f of ['message-view.js','tool-view.js','sse-client.js','app.js'])w.eval(fs.readFileSync(root+f,'utf8'));
const delay=()=>new Promise(r=>setTimeout(r,10));
function drop(){const file=new w.File([new Uint8Array(5*1024*1024)],'large.docx');const e=new w.Event('drop',{bubbles:true,cancelable:true});Object.defineProperty(e,'dataTransfer',{value:{files:[file]}});w.document.getElementById('drop-zone').dispatchEvent(e);}
function done(xhr,bytes){xhr.upload.onload();xhr.status=200;xhr.responseText=JSON.stringify({ok:true,received_bytes:bytes});xhr.onload();}
(async()=>{
  await delay();drop();await delay();
  assert.equal(transfers.length,1);assert.equal(transfers[0].body.get('file').size,2097152);
  transfers[0].upload.onprogress({lengthComputable:true,loaded:1,total:2});assert.equal(w.document.querySelector('progress').value,20,'Progress is over the entire file');
  done(transfers[0],2097152);await delay();assert.equal(transfers[1].body.get('offset'),'2097152');
  assert.equal(finishResolve,undefined,'Do not publish an incomplete upload');
  done(transfers[1],4194304);await delay();assert.equal(transfers[2].body.get('file').size,1048576);
  done(transfers[2],5242880);await delay();assert.equal(w.document.querySelector('progress').value,100);
  assert.match(w.document.getElementById('pending-files').textContent,/解析/);finishResolve();await delay();
  assert.ok(w.document.querySelector('.pending-item button'));
  drop();await delay();transfers[3].onerror();await delay();
  assert.ok(actions.some(a=>a.action==='upload_abort'),'Failed chunked transfer is cancelled');
  assert.equal(w.document.querySelector('progress'),null);
  console.log('PASS ordered chunk upload, total progress, final parsing state and failed-transfer cleanup');w.close();
})().catch(e=>{console.error(e);w.close();process.exitCode=1;});
