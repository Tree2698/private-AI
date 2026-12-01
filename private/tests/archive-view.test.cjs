const assert=require('node:assert/strict');
const fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const root=process.env.PRIVATE_AI_ASSET_ROOT||require('node:path').resolve(__dirname, '../../web/assets') + '/';
const dom=new JSDOM('<body><script id="app-config" type="application/json">{"user":{"id":"fixture-owner"}}</script></body>',{runScripts:'outside-only',url:'http://127.0.0.1/chat/'});
const w=dom.window;
w.eval(fs.readFileSync(root+'document-view.js','utf8'));
const file={id:'c'.repeat(32),filename:'source-code.zip',size_bytes:200};
assert.ok(w.DocumentView.button(file,'upload'),'ZIP receives a preview control');
const requests=[];
w.fetch=async(url,options)=>{
  requests.push({url,options});
  const query=new URL(url,w.location.href).searchParams;
  const member=query.get('member');
  const payload=member===null?{members:[{index:0,name:'src/main.c',text_supported:true},{index:1,name:'include/main.h',text_supported:true}]}:
    member==='0'?{text:'#include <stdio.h>',next_offset:null,total_chars:18}:
    query.get('offset')==='0'?{text:'<img src=x>',next_offset:11,total_chars:27}:{text:'#define VALUE 42',next_offset:null,total_chars:27};
  return {ok:true,headers:new Map([['Content-Type','application/json']]),json:async()=>({ok:true,...payload})};
};
const trigger=w.DocumentView.button(file,'upload');w.document.body.append(trigger);trigger.click();
(async()=>{
  await new Promise(r=>setTimeout(r,10));
  assert.equal(requests[0].url,'api/archive.php?source=upload&id='+'c'.repeat(32),'Archive preview uses the authenticated local extraction endpoint');
  assert.equal(requests[0].options.headers['X-Account-Id'],'fixture-owner');
  const modal=w.document.querySelector('.document-viewer');
  assert.ok(modal.querySelector('.archive-preview').textContent.includes('#include <stdio.h>'));
  const select=modal.querySelector('select');
  assert.equal(select.options[1].textContent,'include/main.h');
  select.value='1';select.dispatchEvent(new w.Event('change'));await new Promise(r=>setTimeout(r,5));
  assert.equal(modal.querySelector('.archive-preview').textContent,'<img src=x>');
  assert.equal(modal.querySelector('.archive-preview img'),null,'Source is displayed as plain text');
  [...modal.querySelectorAll('button')].find(button=>button.textContent==='下一段').click();await new Promise(r=>setTimeout(r,5));
  assert.ok(modal.querySelector('.archive-preview').textContent.includes('#define VALUE 42'));
  modal.querySelector('[aria-label="关闭预览"]').click();
  assert.equal(w.document.querySelector('.document-viewer'),null);
  w.close();console.log('PASS archive member list, selection, pagination, account header and literal source');
})().catch(e=>{console.error(e);w.close();process.exitCode=1;});
