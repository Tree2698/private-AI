const assert = require('node:assert/strict');
const fs = require('node:fs');
const {JSDOM} = require('../vendor-js/node_modules/jsdom');

const assets = process.env.PRIVATE_AI_ASSET_ROOT || (require('node:path').resolve(__dirname, '../../web/assets') + '/');
const chatId = 'a'.repeat(32);
const boot = {csrf:'test-csrf',models:['test-model'],default_model:'test-model',reasoning_efforts:['medium'],default_reasoning_effort:'medium',max_attachments:4,max_file_mb:12};
const ids = ['chat-list','conversation-inner','conversation','current-title','pending-files','status-note','drop-zone','sidebar','mobile-shade','toast'];
const html = '<body data-page="chat"><script id="app-config" type="application/json">' + JSON.stringify(boot) + '</script>' + ids.map(id => '<div id="' + id + '"></div>').join('') + '<select id="model-select"></select><select id="reasoning-select"></select><textarea id="prompt"></textarea><input id="file-input" type="file">' + ['attach','send','menu-button','new-chat','logout'].map(id => '<button id="' + id + '"></button>').join('') + '</body>';

async function until(predicate, message) {
  const deadline = Date.now() + 2500;
  while (!predicate()) {
    if (Date.now() > deadline) throw new Error(message);
    await new Promise(resolve => setTimeout(resolve, 5));
  }
}

function fixture() {
  const dom = new JSDOM(html, {runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true});
  const w = dom.window;
  let releaseHeaders, controller;
  const headers = new Promise(resolve => { releaseHeaders = resolve; });
  const body = new ReadableStream({start(streamController) { controller = streamController; }});
  w.TextDecoder = TextDecoder;
  w.fetch = async (url, options={}) => {
    const data = options.body ? JSON.parse(options.body) : null;
    if (url === 'api/chats.php' && data?.action === 'create') return Response.json({ok:true,chat:{id:chatId,title:'test'}});
    if (url === 'api/chats.php') return Response.json({ok:true,chats:[{id:chatId,title:'test'}]});
    if (url === 'api/stream.php') return headers;
    if (url === 'api/stop.php') return Response.json({ok:true});
    if (url.startsWith('api/messages.php')) return Response.json({ok:true,messages:[{role:'user',content:'test'},{role:'assistant',content:'**回答**'}]});
    throw new Error('Unexpected test URL: ' + url);
  };

  require('./fixtures/jobs-from-stream.cjs')(w);
  for (const file of ['markdown-it.min.js','purify.min.js','message-view.js','tool-view.js','sse-client.js','app.js']) w.eval(fs.readFileSync(assets + file, 'utf8'));
  return {
    w,
    start() { w.document.getElementById('prompt').value = 'test'; w.document.getElementById('send').click(); },
    connect(response=new Response(body,{headers:{'Content-Type':'text/event-stream'}})) { releaseHeaders(response); },
    emit(event, data) { controller.enqueue(new TextEncoder().encode('event: ' + event + '\ndata: ' + JSON.stringify(data) + '\n\n')); },
    close() { controller.close(); },
    disconnect() { controller.error(new Error('Test connection lost')); },
  };
}

async function runningAndStopped() {
  const f = fixture(), doc = f.w.document;
  try {
    await new Promise(resolve => setTimeout(resolve, 0));
    f.start();
    await until(() => doc.querySelector('.assistant .generation-status'), 'AI must show a loading indicator before response headers arrive');
    assert.equal(doc.querySelectorAll('.assistant .generation-status .typing i').length, 3);
    assert.equal(doc.querySelector('.assistant').getAttribute('aria-busy'), 'true');
    assert.ok(doc.querySelector('.generation-status').textContent.includes('正在连接模型'));
    f.connect();
    await until(() => doc.querySelector('.generation-status')?.textContent.includes('正在思考'), 'Waiting for the first token must remain visible');
    f.emit('tool', {id:'call_1',name:'read_file',status:'running'});
    await until(() => doc.querySelector('.tool-step'), 'Tool event not rendered');
    assert.ok(doc.querySelector('.generation-status').textContent.includes('正在处理文件/技能'));
    assert.equal(doc.querySelectorAll('.generation-status .typing i').length, 3, 'Tool calls keep the AI animation');
    f.emit('tool', {id:'call_1',name:'read_file',status:'done'});
    f.emit('delta', {text:'**回答**'});
    await until(() => doc.querySelector('.assistant strong'), 'Stream text not rendered');
    assert.ok(doc.querySelector('.generation-status').textContent.includes('正在生成'));
    assert.equal(doc.querySelectorAll('.generation-status .typing i').length, 3, 'Text output keeps the AI animation');
    doc.getElementById('send').click();
    assert.ok(doc.querySelector('.generation-status').textContent.includes('正在停止'));
    f.emit('done', {status:'stopped'});
    f.close();
    await until(() => !doc.getElementById('send').classList.contains('stop-mode'), 'Stop did not reset the UI');
    assert.equal(doc.querySelector('.generation-status'), null, 'Completed requests remove the indicator');
    assert.equal(doc.querySelector('.assistant[aria-busy="true"]'), null);
    assert.equal(doc.querySelector('.stream-answer'), null, 'Completed responses have no blinking stream cursor');
  } finally { f.w.close(); }
}

async function failedRequest(disconnected) {
  const f = fixture(), doc = f.w.document;
  try {
    await new Promise(resolve => setTimeout(resolve, 0));
    f.start();
    await until(() => doc.querySelector('.generation-status'), 'Missing loading state before error');
    if (disconnected) {
      f.connect();
      await until(() => doc.getElementById('send').classList.contains('stop-mode'), 'Stream did not start');
      f.emit('delta', {text:'部分回答'});
      await until(() => doc.querySelector('.stream-answer')?.textContent.includes('部分回答'), 'Partial reply not rendered');
      f.disconnect();
    } else {
      f.connect(Response.json({ok:false,error:'Test service unavailable'}, {status:503}));
    }
    await until(() => !doc.querySelector('.generation-status') && !doc.getElementById('send').disabled, 'Failed requests must clear the loading state');
    assert.equal(doc.querySelector('.assistant[aria-busy="true"]'), null);
    assert.equal(doc.querySelector('.stream-answer'), null);
  } finally { f.w.close(); }
}

(async () => {
  await runningAndStopped();
  await failedRequest(false);
  await failedRequest(true);
  console.log('PASS AI loading through connection, tool calls, text, stop, HTTP error and disconnection');
})().catch(error => { console.error(error); process.exitCode = 1; });
