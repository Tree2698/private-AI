(() => {
  'use strict';
  const md = window.markdownit?.({html:false,linkify:true,breaks:true,typographer:false});
  // Some relays return model emphasis with each asterisk escaped. Recover only
  // paired markers in prose; Markdown still protects inline and fenced code.
  if (md) md.inline.ruler.before('escape','escaped_model_bold',(state,silent)=>{
    const marker='\\*\\*', start=state.pos;
    if (!state.src.startsWith(marker,start)) return false;
    const end=state.src.indexOf(marker,start+marker.length);
    if (end<0 || end+marker.length>state.posMax) return false;
    const content=state.src.slice(start+marker.length,end);
    if (!content || content.length>2000 || /\n|^\s|\s$/.test(content)) return false;
    if (!silent) {
      state.push('strong_open','strong',1);
      const children=[];state.md.inline.parse(content,state.md,state.env,children);
      for(const token of children){token.level+=state.level;state.tokens.push(token);}
      state.push('strong_close','strong',-1);
    }
    state.pos=end+marker.length;return true;
  });
  if (md) md.renderer.rules.image = (tokens, index) => {
    const token=tokens[index], url=token.attrGet('src')||'', alt=token.content||'查看图片';
    return /^https?:\/\//i.test(url) && md.validateLink(url)
      ? '<a href="'+md.utils.escapeHtml(url)+'">'+md.utils.escapeHtml(alt)+'</a>'
      : md.utils.escapeHtml(alt);
  };
  // Parse math before Markdown escapes its delimiters; KaTeX runs after sanitization.
  if (md && typeof window.texmath === 'function') {
    md.use(window.texmath,{delimiters:['dollars','brackets'],engine:{renderToString:()=>''}});
    // Some replies place display delimiters after prose instead of on a new line.
    md.inline.ruler.before('escape','math_inline_display',(state,silent)=>{
      const start=state.pos;
      if (!state.src.startsWith('\\[',start)) return false;
      const end=state.src.indexOf('\\]',start+2);
      if (end<0 || end+2>state.posMax || state.src.slice(start+2,end).includes('\n')) return false;
      if (!silent) {
        const token=state.push('math_inline_display','math',0);
        token.content=state.src.slice(start+2,end);token.markup='\\[';
      }
      state.pos=end+2;return true;
    });
    const placeholder=(tokens,index)=>{
      const token=tokens[index];
      const display=token.type!=='math_inline';
      const cls=display?'math-source math-block':'math-source';
      const label=token.type==='math_block_eqno'&&token.info?' <span class="math-number">('+md.utils.escapeHtml(token.info)+')</span>':'';
      const open=token.markup||token.tag||'';
      const close=open==='\\('?'\\)':open==='\\['?'\\]':open;
      const original=open+token.content+close;
      return '<span class="'+cls+'" title="'+md.utils.escapeHtml(original)+'">'+md.utils.escapeHtml(token.content)+'</span>'+label;
    };
    for (const type of ['math_inline','math_inline_double','math_inline_display','math_block','math_block_eqno']) md.renderer.rules[type]=placeholder;
  }
  const tags=['p','br','hr','span','h1','h2','h3','h4','h5','h6','strong','b','em','i','del','s','blockquote','pre','code','ul','ol','li','a','table','thead','tbody','tfoot','tr','th','td','dl','dt','dd','sup','sub','kbd','mark'];
  function render(node, source, formatted=true) {
    node.classList.toggle('markdown-body',formatted);
    if (!formatted || !md || !window.DOMPurify) { node.textContent=source; return; }
    const fragment=window.DOMPurify.sanitize(md.render(source),{
      ALLOWED_TAGS:tags,ALLOWED_ATTR:['href','title','class','start'],
      ALLOW_DATA_ATTR:false,ALLOW_ARIA_ATTR:false,SANITIZE_NAMED_PROPS:true,RETURN_DOM_FRAGMENT:true,
    });
    node.replaceChildren(fragment);
    for (const element of node.querySelectorAll('.math-source')) {
      const source=element.textContent;
      if (!window.katex || source.length>20000) { element.textContent=element.title||source; continue; }
      try {
        const html=window.katex.renderToString(source,{
          displayMode:element.classList.contains('math-block'),output:'mathml',
          throwOnError:false,trust:false,strict:'ignore',maxExpand:1000,maxSize:50
        });
        const safe=window.DOMPurify.sanitize(html,{
          USE_PROFILES:{html:true,mathMl:true},FORBID_TAGS:['annotation-xml'],
          FORBID_ATTR:['style','href','xlink:href'],RETURN_DOM_FRAGMENT:true
        });
        element.replaceChildren(safe);
      } catch (_) { element.textContent=element.title||source; }
    }
    for (const a of node.querySelectorAll('a')) {a.target='_blank';a.rel='noopener noreferrer nofollow';}
    for (const pre of node.querySelectorAll('pre')) {
      const code=pre.querySelector('code');if(!code)continue;
      const frame=document.createElement('div');frame.className='code-frame';
      const bar=document.createElement('div');bar.className='code-toolbar';
      const language=document.createElement('span');language.textContent=(code.className.match(/(?:^|\s)language-([\w+-]+)/)||[])[1]||'代码';
      const copy=document.createElement('button');copy.type='button';copy.textContent='复制代码';
      copy.addEventListener('click',async()=>{
        try{await navigator.clipboard.writeText(code.textContent);copy.textContent='已复制';}
        catch(_){copy.textContent='请选中文字复制';}
      });
      bar.append(language,copy);pre.replaceWith(frame);frame.append(bar,pre);
    }
  }
  function stream(node,onPaint=()=>{}) {
    let source='',timer=null,painted=false,disposed=false;
    const paint=()=>{timer=null;if(disposed)return;render(node,source);painted=true;onPaint();};
    return {
      append(delta){if(disposed)return;source+=delta;if(!painted)paint();else if(timer===null)timer=setTimeout(paint,80);},
      flush(){if(disposed)return;if(timer!==null)clearTimeout(timer);paint();},
      dispose(){disposed=true;if(timer!==null)clearTimeout(timer);timer=null;},
    };
  }
  let viewer=null,viewerImage=null,viewerTitle=null,zoomButton=null,opener=null;
  function cleanViewer(){viewer?.classList.remove('zoomed');viewerImage?.removeAttribute('src');if(opener?.isConnected)opener.focus();opener=null;}
  function closeImage(){if(!viewer)return;if(typeof viewer.close==='function')viewer.close();else viewer.removeAttribute('open');cleanViewer();}
  function openImage(src,name,trigger) {
    let url;try{url=new URL(src,location.href);}catch(_){return;}
    if(url.origin!==location.origin || url.pathname!=='/chat/api/file.php' || !/^[a-f0-9]{32}$/.test(url.searchParams.get('id')||''))return;
    if(!viewer){
      viewer=document.createElement('dialog');viewer.className='image-viewer';viewer.setAttribute('aria-label','图片预览');
      const header=document.createElement('div');header.className='image-viewer-toolbar';
      viewerTitle=document.createElement('span');viewerTitle.className='image-viewer-title';
      zoomButton=document.createElement('button');zoomButton.type='button';zoomButton.textContent='原始尺寸';
      const toggleZoom=()=>{const zoomed=viewer.classList.toggle('zoomed');zoomButton.textContent=zoomed?'适应屏幕':'原始尺寸';};
      zoomButton.addEventListener('click',toggleZoom);
      const close=document.createElement('button');close.type='button';close.textContent='关闭';close.setAttribute('aria-label','关闭图片预览');close.addEventListener('click',closeImage);
      header.append(viewerTitle,zoomButton,close);
      const stage=document.createElement('div');stage.className='image-viewer-stage';
      viewerImage=document.createElement('img');viewerImage.className='viewer-image';viewerImage.addEventListener('click',toggleZoom);stage.append(viewerImage);
      stage.addEventListener('click',e=>{if(e.target===stage)closeImage();});
      viewer.append(header,stage);viewer.addEventListener('close',cleanViewer);
      viewer.addEventListener('keydown',e=>{if(e.key==='Escape'&&typeof viewer.showModal!=='function')closeImage();});
      document.body.append(viewer);
    }
    opener=trigger||document.activeElement;viewerTitle.textContent=name;viewerImage.alt=name;viewerImage.src=url.href;
    viewer.classList.remove('zoomed');zoomButton.textContent='原始尺寸';
    if(typeof viewer.showModal==='function')viewer.showModal();else viewer.setAttribute('open','');
  }
  window.MessageView={render,stream,openImage,closeImage};
})();
