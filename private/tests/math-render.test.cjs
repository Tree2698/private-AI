const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {JSDOM}=require('../vendor-js/node_modules/jsdom');
const root=process.env.PRIVATE_AI_ASSET_ROOT || (require('node:path').resolve(__dirname, '../../web/assets') + '/');
function createView(withRenderer=true) {
  const dom=new JSDOM('<!doctype html><body><div id="output"></div></body>',{
    runScripts:'outside-only',url:'http://127.0.0.1/chat/',pretendToBeVisual:true
  });
  const w=dom.window;
  for(const file of ['markdown-it.min.js','purify.min.js','texmath.js','katex.min.js','message-view.js']) {
    if(file==='katex.min.js' && !withRenderer) continue;
    const name=path.join(root,file);
    if(fs.existsSync(name)) w.eval(fs.readFileSync(name,'utf8'));
  }
  return {dom,w,target:w.document.getElementById('output')};
}
(async()=>{
  const {dom,w,target}=createView();
  w.MessageView.render(target,'行内 \\(x_1=\\frac{1}{2}\\) 以及 $y^2$。');
  assert.equal(target.querySelectorAll('math').length,2,'Both bracket and dollar inline formulas render as mathematics');
  assert.ok(target.querySelector('math mfrac'),'Fraction has numerator and denominator rather than literal LaTeX');
  assert.ok(target.querySelector('math msup'),'Exponent is rendered semantically');
  w.MessageView.render(target,'$$\n\\int_0^1 x^2\\,dx=\\frac{1}{3}\n$$\n\n\\[\n\\begin{aligned}a&=b+c\\\\d&=e\\end{aligned}\n\\]');
  assert.equal(target.querySelectorAll('math[display="block"]').length,2,'Both multiline display delimiters produce block formulas');
  assert.ok(target.querySelector('math mtable'),'Aligned equations preserve their rows');
  w.MessageView.render(target,'下面是公式：\n\\[\n\\frac{a}{b}\n\\]\n继续说明。');
  assert.ok(target.querySelector('math[display="block"] mfrac'),'Display math on the next line interrupts a preceding paragraph without requiring a blank line');
  w.MessageView.render(target,'\\[x^2\\] 后面还有解释。');
  assert.ok(target.querySelector('math msup'),'A standalone opening delimiter renders math');
  assert.ok(target.textContent.includes('后面还有解释。'),'Text after a closing display delimiter is preserved');
  w.MessageView.render(target,'- 列表：\n  \\[\n  \\frac{1}{2}\n  \\]\n\n> 引用：\n> \\[\n> a^2=b\n> \\]');
  assert.ok(target.querySelector('li math mfrac'),'Display math renders inside a list');
  assert.ok(target.querySelector('blockquote math msup'),'Display math renders inside a blockquote');
  w.MessageView.render(target,'句子中的展示公式 \\[ x^2 + y^2 = z^2 \\]。');
  assert.ok(target.querySelector('math[display="block"] msup'),'Bracket display math renders when it follows prose on the same line');
  const tick=String.fromCharCode(96);
  w.MessageView.render(target,'价格是 \\$10 和 \\$20，代码 '+tick+'\\(x\\)'+tick+'。\n\n'+tick.repeat(3)+'latex\n$x^2$ \\(y\\)\n'+tick.repeat(3));
  assert.equal(target.querySelectorAll('math').length,0,'Escaped prices and literal code stay literal');
  assert.ok(target.querySelector('pre code').textContent.includes('$x^2$'),'Formula delimiters inside code fences remain intact');
  w.MessageView.render(target,'价格是 $10 和 $20。');
  assert.equal(target.querySelectorAll('math').length,0,'Ordinary dollar prices are not mistaken for math');
  w.MessageView.render(target,'\\(x^2\\) **用户输入**',false);
  assert.equal(target.textContent,'\\(x^2\\) **用户输入**','Unformatted user text remains literal');
  assert.equal(target.children.length,0);
  const streamed=w.MessageView.stream(target);
  streamed.append('结果 \\(\\frac{1}');streamed.flush();
  assert.equal(target.querySelectorAll('math').length,0,'An incomplete streaming formula is not rendered prematurely');
  streamed.append('{2}\\)。');streamed.flush();
  assert.ok(target.querySelector('math mfrac'),'Streaming formula is rendered when its closing delimiter arrives');
  streamed.dispose();
  w.MessageView.render(target,'\\(\\href{javascript:alert(1)}{click}\\) \\(\\htmlClass{evil}{x}\\) <img src=x onerror=alert(1)>');
  assert.equal(target.querySelector('script,iframe,img,[onerror]'),null,'Untrusted messages cannot inject active HTML');
  for(const link of target.querySelectorAll('a')) assert.ok(!/^javascript:/i.test(link.getAttribute('href')||''));
  const fallback=createView(false);
  fallback.w.MessageView.render(fallback.target,'\\(x^2\\) 与 $y^2$');
  assert.ok(fallback.target.textContent.includes('\\(x^2\\)') && fallback.target.textContent.includes('$y^2$'),'A missing renderer preserves formula delimiters and contents');
  fallback.dom.window.close();
  dom.window.close();
  console.log('PASS math delimiters, code and currency boundaries, stream updates, safe output and fallback');
})().catch(error=>{console.error(error);process.exitCode=1;});