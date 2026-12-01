const assert=require('node:assert/strict');
const fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const path=(process.env.PRIVATE_AI_ASSET_ROOT || (require('node:path').resolve(__dirname, '../../web/assets') + '/'))+'conversation-memory.js';
assert.ok(fs.existsSync(path),'Conversation memory editor must exist');
const dom=new JSDOM('<button id="memory">记忆</button>',{runScripts:'outside-only',url:'http://127.0.0.1/chat/'});
const w=dom.window;
w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
w.confirm=()=>true;
w.eval(fs.readFileSync(path,'utf8'));
let current='a'.repeat(32),pending=null,posts=[],ensureGate=null;
const values=new Map([[current,{content:'A private memory',revision:'1'.repeat(64)}],['b'.repeat(32),{content:'B private memory',revision:'2'.repeat(64)}]]);
const request=async(endpoint,{data}={})=>{
  if(pending){const p=pending;pending=null;return p;}
  if(data){posts.push(data);const old=values.get(data.chat_id);if(data.revision!==old.revision)throw Error('会话记忆已更新，请重新读取后再保存。');const saved={content:data.content,revision:'3'.repeat(64)};values.set(data.chat_id,saved);return saved;}
  return values.get(new URLSearchParams(endpoint.split('?')[1]).get('chat_id'));
};
const editor=w.ConversationMemory.mount({button:w.document.getElementById('memory'),request,ensureChat:async()=>{if(ensureGate)await ensureGate;return current;},currentChat:()=>current,isBusy:()=>false,toast:()=>{}});
const tick=()=>new Promise(r=>setTimeout(r,0));
(async()=>{
  await editor.open();let area=w.document.querySelector('textarea');const dialog=w.document.querySelector('dialog');
  assert.equal(area.value,'A private memory');assert.equal(dialog.open,true);
  area.value='A edited';w.document.querySelector('[data-action="save"]').click();await tick();
  assert.equal(posts[0].chat_id,'a'.repeat(32));assert.equal(values.get(current).content,'A edited');
  editor.close();current='b'.repeat(32);await editor.open();assert.equal(area.value,'B private memory');
  w.document.querySelector('[data-action="clear"]').click();assert.equal(area.value,'');assert.equal(values.get(current).content,'B private memory','Clear only changes editor until saved');
  w.document.querySelector('[data-action="reload"]').click();await tick();assert.equal(area.value,'B private memory');
  values.get(current).revision='4'.repeat(64);area.value='stale';w.document.querySelector('[data-action="save"]').click();await tick();
  assert.equal(values.get(current).content,'B private memory');assert.match(w.document.querySelector('[role="status"]').textContent,/重新读取/);
  editor.close();let resolve;pending=new Promise(r=>resolve=r);const opening=editor.open();await tick();editor.close();current='a'.repeat(32);await editor.open();resolve({content:'late B response',revision:'5'.repeat(64)});await opening;
  assert.equal(area.value,'A edited','Late previous-chat response cannot replace current memory');
  current='b'.repeat(32);area.value='wrong chat';w.document.querySelector('[data-action="save"]').click();await tick();
  assert.equal(values.get(current).content,'B private memory','Switching chat invalidates an open editor');
  editor.close();let finishEnsure;ensureGate=new Promise(r=>finishEnsure=r);const creating=editor.open();await tick();w.document.querySelector('[data-action="close"]').click();assert.equal(dialog.open,true,'Creation must finish before user can switch conversations');finishEnsure();await creating;editor.close();
  dom.window.close();console.log('PASS conversation memory editor save, clear, reload, conflicts and stale-chat isolation');
})().catch(e=>{console.error(e);dom.window.close();process.exitCode=1;});
