const assert=require('node:assert/strict');
const fs=require('node:fs');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const path=process.env.PRIVATE_AI_ASSET_ROOT || (require('node:path').resolve(__dirname, '../../web/assets') + '/');
const dom=new JSDOM('<!doctype html><body><button id="opener">image</button><div id="output"></div></body>',{runScripts:'outside-only',url:'http://127.0.0.1/chat/'});
const w=dom.window;
for(const name of ['markdown-it.min.js','purify.min.js','message-view.js']){
  assert.ok(fs.existsSync(path+name),name+' must exist for formatted replies');w.eval(fs.readFileSync(path+name,'utf8'));
}
const target=w.document.getElementById('output');
w.MessageView.render(target,'## 标题\n\n**加粗** 与 `GPIO1`\n\n```c\nGpioDataRegs.GPADAT.bit.GPIO1 = 1;\n```\n\n> 引用\n\n- 第一项\n- 第二项\n\n| A | B |\n|---|---|\n|1|2|');
for(const tag of ['h2','strong','code','pre','blockquote','ul','table'])assert.ok(target.querySelector(tag),'renders '+tag);
assert.ok(target.querySelector('.code-frame button'),'code block has copy button');
w.MessageView.render(target,'<script>window.hacked=1</script>\n\n[x](javascript:alert(1)) ![x](https://untrusted.example/track.png)\n\n<img src=x onerror=alert(1)>\n\n[link](https://example.com)');
assert.equal(w.hacked,undefined);assert.equal(target.querySelector('script,img,iframe,svg'),null);
for(const a of target.querySelectorAll('a')){assert.ok(!/^javascript:/i.test(a.getAttribute('href')));assert.ok(a.rel.includes('noopener'));}
w.MessageView.render(target,'User <b>literal</b> **text**',false);assert.equal(target.textContent,'User <b>literal</b> **text**');assert.equal(target.children.length,0);
(async()=>{
  let paints=0;const stream=w.MessageView.stream(target,()=>paints++);for(let i=0;i<100;i++)stream.append('x');
  assert.ok(paints<=2,'100 deltas must batch instead of 100 full redraws');stream.flush();assert.equal(target.textContent.trimEnd(),'x'.repeat(100));
  assert.ok(paints<=3,'completion flush is bounded');stream.dispose();
  const opener=w.document.getElementById('opener');opener.focus();
  w.MessageView.openImage('/chat/api/file.php?id='+ 'a'.repeat(32),'test image',opener);
  assert.ok(w.document.querySelector('dialog img'));assert.equal(w.document.querySelector('dialog img').alt,'test image');
  w.MessageView.closeImage();assert.equal(w.document.querySelector('dialog').hasAttribute('open'),false);
  console.log('PASS Markdown, XSS boundaries, raw user text, batched stream and private image viewer');w.close();
})().catch(e=>{console.error(e);process.exitCode=1});
