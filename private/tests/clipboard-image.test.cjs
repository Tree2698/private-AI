const assert=require('node:assert/strict'),fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const root=process.env.PRIVATE_AI_ASSET_ROOT||require('node:path').resolve(__dirname, '../../web/assets') + '/';
const boot={csrf:'fixture',models:['test'],default_model:'test',reasoning_efforts:['low'],default_reasoning_effort:'low',max_attachments:4,max_file_mb:48};
const ids=['chat-list','conversation-inner','conversation','current-title','pending-files','status-note','drop-zone','sidebar','mobile-shade','toast'];
const html='<body data-page="chat"><script id="app-config" type="application/json">'+JSON.stringify(boot)+'</script><div id="app">'+ids.map(id=>'<div id="'+id+'"></div>').join('')+'<select id="model-select"></select><select id="reasoning-select"></select><textarea id="prompt"></textarea><input id="file-input" type="file">'+['attach','send','menu-button','new-chat','logout'].map(id=>'<button id="'+id+'"></button>').join('')+'</div></body>';
const dom=new JSDOM(html,{runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true}),w=dom.window;
w.requestAnimationFrame=fn=>setTimeout(fn,0);let uploads=[];
w.fetch=async(url,options={})=>{
  if(url==='api/chats.php'&&options.method==='POST')return Response.json({ok:true,chat:{id:'a'.repeat(32),title:'新对话'}});
  if(url==='api/chats.php')return Response.json({ok:true,chats:[]});
  if(url==='api/upload.php'){
    const file=options.body.get('file');uploads.push({name:file.name,type:file.type,size:file.size});
    return Response.json({ok:true,file:{id:String(uploads.length).repeat(32),filename:file.name,mime:file.type,is_image:true}});
  }
  throw Error('Unexpected fixture URL '+url);
};
w.XMLHttpRequest=class{
  constructor(){this.upload={};}
  open(method,url){this.method=method;this.url=url;}
  setRequestHeader(){}
  async send(body){const response=await w.fetch(this.url,{method:this.method,body});this.status=response.status;this.responseText=await response.text();this.onload();}
};
for(const f of ['markdown-it.min.js','purify.min.js','message-view.js','tool-view.js','sse-client.js','app.js'])w.eval(fs.readFileSync(root+f,'utf8'));
function paste(data,target=w.document.getElementById('prompt')){const event=new w.Event('paste',{bubbles:true,cancelable:true});Object.defineProperty(event,'clipboardData',{value:data});target.dispatchEvent(event);return event;}
async function waitCount(count){const deadline=Date.now()+1500;while(uploads.length<count){if(Date.now()>deadline)throw Error('Screenshot was not uploaded');await new Promise(r=>setTimeout(r,10));}await new Promise(r=>setTimeout(r,0));}
(async()=>{
  await new Promise(r=>setTimeout(r,0));
  const text=paste({items:[{kind:'string',type:'text/plain'}],files:[],getData:()=> '普通文字'});
  assert.equal(text.defaultPrevented,false,'Normal text paste keeps its native behavior');
  const image=new w.File(['fixture-png'],'',{type:'image/png'});
  const screenshot=paste({items:[{kind:'file',type:'image/png',getAsFile:()=>image}],files:[],getData:()=>''});
  assert.equal(screenshot.defaultPrevented,true,'Image-only clipboard paste is handled by the app');
  await waitCount(1);
  assert.match(uploads[0].name,/\.png$/i,'A clipboard image without a filename gets a PNG name');
  assert.equal(uploads[0].type,'image/png');
  assert.ok(w.document.querySelector('.pending-item img[src^="api/file.php?id="]'),'Pasted screenshot has a preview in the composer');
  const fallback=new w.File(['fixture-webp'],'',{type:'image/webp'});
  paste({items:[],files:[fallback],getData:()=>''});await waitCount(2);
  assert.match(uploads[1].name,/\.webp$/i,'Clipboard files fallback is supported');
  const mixed=new w.File(['fixture-jpeg'],'',{type:'image/jpeg'});
  const combined=paste({items:[{kind:'file',type:'image/jpeg',getAsFile:()=>mixed}],files:[],getData:()=> '一起粘贴的文字'});
  assert.equal(combined.defaultPrevented,false,'Text in a mixed clipboard can still be pasted normally');
  await waitCount(3);assert.match(uploads[2].name,/\.jpe?g$/i);
  const bodyImage=new w.File(['fixture-png'],'',{type:'image/png'});
  const pagePaste=paste({items:[{kind:'file',type:'image/png',getAsFile:()=>bodyImage}],files:[],getData:()=>''},w.document.body);
  assert.equal(pagePaste.defaultPrevented,true,'A screenshot can also be pasted when the chat page has focus');
  await waitCount(4);
  const otherInput=w.document.createElement('input');w.document.body.append(otherInput);
  const elsewhere=paste({items:[{kind:'file',type:'image/png',getAsFile:()=>bodyImage}],files:[],getData:()=>''},otherInput);
  assert.equal(elsewhere.defaultPrevented,false,'Pasting into a different input does not attach an image');
  console.log('PASS screenshot paste, filename, thumbnail, file fallback and ordinary text paste');w.close();
})().catch(e=>{console.error(e);w.close();process.exitCode=1;});
