const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {test} = require('node:test');
const {JSDOM} = require('../vendor-js/node_modules/jsdom');

const root = path.resolve(__dirname, '../../web');
const page = fs.readFileSync(path.join(root, 'index.php'), 'utf8');
const markup = page.slice(page.indexOf('  <div class="app-layout"'), page.lastIndexOf('<?php endif; ?>'));
const assets = path.join(root, 'assets');
const chatId = 'a'.repeat(32);
const accountId = 'b'.repeat(32);

function start(fetch, activeChat) {
  const boot = {csrf:'fixture',models:['synthetic-model'],default_model:'synthetic-model',user:{id:accountId}};
  const dom = new JSDOM(`<body data-page="chat"><script id="app-config" type="application/json">${JSON.stringify(boot)}</script>${markup.replace(/<\?[\s\S]*?\?>/g, '')}</body>`, {
    runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true,
  });
  if (activeChat) dom.window.sessionStorage.setItem('private-ai-active-chat:/chat/:' + accountId, activeChat);
  dom.window.fetch = fetch;
  for (const file of ['message-view.js','tool-view.js','app.js']) dom.window.eval(fs.readFileSync(path.join(assets,file),'utf8'));
  return dom.window;
}

async function until(predicate) {
  for (let i=0;i<220;i++) {
    if (predicate()) return;
    await new Promise(resolve => setTimeout(resolve,10));
  }
  assert.fail('Expected UI state did not appear');
}

const list = () => Response.json({ok:true,chats:[{id:chatId,title:'历史对话'}]});

test('refresh recovers a temporary load failure and restores the current chat', async () => {
  let attempts=0;
  const window = start(async url => {
    if (url === 'api/chats.php') {
      if (++attempts===1) throw new TypeError('Load failed');
      if (attempts===2) return new Response('<html>Proxy temporarily unavailable</html>',{status:503});
      return list();
    }
    assert.equal(url,'api/messages.php?chat_id='+chatId);
    return Response.json({ok:true,messages:[{role:'user',content:'重新加载后仍在同一对话'}]});
  }, chatId);
  try {
    await until(() => window.document.querySelector('#conversation-inner').textContent.includes('重新加载后仍在同一对话'));
    assert.equal(attempts,3);
    assert.equal(window.document.querySelector('.chat-entry.active button').textContent,'历史对话');
  } finally { window.close(); }
});

test('persistent boot failure offers an in-place retry', async () => {
  let available=false;
  const window = start(async () => available ? list() : new Response(null,{status:503}));
  try {
    await until(() => !!window.document.querySelector('#chat-list button'));
    const retry = window.document.querySelector('#chat-list button');
    assert.match(retry.textContent,/重试/);
    available=true;
    retry.click();
    await until(() => !!window.document.querySelector('.chat-switch'));
    assert.equal(window.document.querySelector('.chat-switch').textContent,'历史对话');
  } finally { window.close(); }
});

test('a failed message load keeps its chat selected and can be retried', async () => {
  let available=false;
  const window = start(async url => {
    if (url === 'api/chats.php') return list();
    return available ? Response.json({ok:true,messages:[{role:'user',content:'聊天记录已恢复'}]}) : new Response(null,{status:504});
  }, chatId);
  try {
    await until(() => !!window.document.querySelector('#conversation-inner .history-retry button'));
    assert.ok(window.document.querySelector('.chat-entry.active'));
    available=true;
    window.document.querySelector('#conversation-inner .history-retry button').click();
    await until(() => window.document.querySelector('#conversation-inner').textContent.includes('聊天记录已恢复'));
  } finally { window.close(); }
});

test('a new tab restores a running job and later reads its stored reply', async () => {
  const user = {id:12,role:'user',content:'关页前发送的任务'};
  const reply = {id:13,role:'assistant',content:'标签页关闭时完成的回复'};
  const remote = {status:'running',message_id:12,request_id:'c'.repeat(32),chat_id:chatId};
  const fetch = async url => {
    if (url==='api/chats.php') return Response.json({ok:true,chats:[{id:chatId,title:'后台会话',job:remote}]});
    if (url.startsWith('api/stream.php?')) return Response.json({ok:true,job:remote,events:[{seq:1,kind:'delta',data:{text:'正在写回复'}}].filter(e=>e.seq>Number(new URL(url,'http://127.0.0.1').searchParams.get('after')))});
    assert.ok(url.startsWith('api/messages.php?'));
    return Response.json({ok:true,messages:remote.status==='completed'?[user,reply]:[user]});
  };
  const first = start(fetch, chatId);
  try {
    await until(()=>first.document.querySelector('.chat-running'));
    await until(()=>first.document.querySelector('.stream-answer')?.textContent==='正在写回复');
    assert.equal([...first.document.querySelectorAll('.message.user')].length,1);
  } finally {first.close();}
  remote.status='completed';
  const second = start(fetch, chatId);
  try {
    await until(()=>second.document.querySelector('.assistant .message-text')?.textContent===reply.content);
    assert.equal(second.document.querySelector('.chat-running'),null);
  } finally {second.close();}
});

test('chat shows account models and saved tool activity after reopening', async () => {
  const window = start(async (url, options) => {
    assert.equal(options.headers['X-Account-Id'], accountId);
    if (url === 'api/account.php?models=1') return Response.json({ok:true,source:'relay',models:['provider/one','provider/two']});
    if (url === 'api/chats.php') return list();
    return Response.json({ok:true,messages:[
      {role:'user',content:'read a file',tool_steps:[{id:'call_1',name:'read_file',status:'done'}]},
      {role:'assistant',content:'done'},
    ]});
  }, chatId);
  try {
    const doc = window.document;
    const select = doc.getElementById('model-select');
    await until(()=>select.options.length===2 && doc.querySelector('.tool-history'));
    assert.deepEqual([...select.options].map(option=>option.value),['provider/one','provider/two']);
    select.value='provider/two';select.dispatchEvent(new window.Event('change'));
    assert.equal(window.localStorage.getItem('private-ai-model-v2-'+accountId),'provider/two');
    const details = doc.querySelector('.tool-history');
    details.querySelector('summary').click();
    assert.equal(details.open,true);
    assert.match(details.textContent,/read_file.*完成/);
  } finally {window.close();}
});
