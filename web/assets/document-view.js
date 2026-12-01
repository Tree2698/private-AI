(() => {
  'use strict';
  const LIMIT=48*1024*1024;
  let active=null,pdfLibrary=null;
  const types={pdf:'application/pdf',docx:'application/vnd.openxmlformats-officedocument.wordprocessingml.document'};
  const archiveExts=new Set(['zip','tar','gz','tgz']);
  const isArchive=ext=>archiveExts.has(ext);
  function kind(file,source) {
    if(!file||!['upload','artifact'].includes(source)||typeof file.id!=='string'||!/^[a-f0-9]{32}$/.test(file.id)||typeof file.filename!=='string')return null;
    const ext=file.filename.split('.').pop().toLowerCase();
    return Object.hasOwn(types,ext)||isArchive(ext)?ext:null;
  }
  function url(file,source) {return 'api/download.php?'+(source==='upload'?'source=upload&':'')+'id='+encodeURIComponent(file.id);}
  function contentUrl(file,source,ext) {return isArchive(ext)?'api/archive.php?source='+encodeURIComponent(source)+'&id='+encodeURIComponent(file.id):url(file,source);}
  async function archiveJson(target, options) {
    const response = await fetch(target, options);
    if (response.headers.get('Content-Type')?.split(';')[0] !== 'application/json') throw new Error('无法读取压缩包。');
    const payload = await response.json();
    if (!response.ok || !payload.ok) throw new Error(payload.error || '无法读取压缩包。');
    return payload;
  }

  async function showArchive(target, options, tools, status, content) {
    const {members} = await archiveJson(target, options);
    if (options.signal.aborted) return;
    if (!Array.isArray(members) || members.length > 512) throw new Error('压缩包列表无效。');

    const select = document.createElement('select');
    select.setAttribute('aria-label', '压缩包内的文件');
    for (const member of members) {
      const option = document.createElement('option');
      option.value = member.index;
      option.textContent = member.name + (member.text_supported ? '' : '（无文本预览）');
      option.disabled = !member.text_supported;
      select.append(option);
    }
    const previous = document.createElement('button');
    previous.type = 'button';
    previous.textContent = '上一段';
    const next = document.createElement('button');
    next.type = 'button';
    next.textContent = '下一段';
    const range = document.createElement('span');
    tools.replaceChildren(select, previous, range, next);
    tools.setAttribute('aria-label', '压缩包成员与文本分页');
    const pre = document.createElement('pre');
    pre.className = 'archive-preview';
    content.replaceChildren(pre);

    let serial = 0;
    let offsets = [0];
    let nextOffset = null;
    async function readMember(offset) {
      const token = ++serial;
      previous.disabled = next.disabled = true;
      pre.textContent = range.textContent = '';
      status.textContent = '正在读取文件…';
      try {
        const member = encodeURIComponent(select.value);
        const data = await archiveJson(target + '&member=' + member + '&offset=' + offset, options);
        if (options.signal.aborted || token !== serial) return;
        if (typeof data.text !== 'string' || data.text.length > 16000) throw new Error('文件预览无效。');
        pre.textContent = data.text;
        content.scrollTop = 0;
        range.textContent = (offset + 1) + '–' + (data.next_offset ?? data.total_chars) + ' / ' + data.total_chars + ' 字';
        nextOffset = data.next_offset;
        next.disabled = nextOffset === null;
        status.textContent = '';
      } catch (error) {
        if (options.signal.aborted || token !== serial) return;
        status.textContent = error.message || '无法读取这个文件。';
      } finally {
        if (!options.signal.aborted && token === serial) previous.disabled = offsets.length <= 1;
      }
    }
    select.onchange = () => { offsets = [0]; readMember(0); };
    previous.onclick = () => { offsets.pop(); readMember(offsets.at(-1)); };
    next.onclick = () => { offsets.push(nextOffset); readMember(nextOffset); };
    const first = members.find(member => member.text_supported);
    if (first) {
      select.value = first.index;
      await readMember(0);
    } else {
      previous.disabled = next.disabled = true;
      status.textContent = members.length ? '包内文件可在列表中查看名称。当前没有可预览的文本。' : '压缩包没有文件。';
    }
  }
  function button(file,source='upload') {
    if(!kind(file,source))return null;
    const control=document.createElement('button');control.type='button';control.className='document-preview-button';
    control.textContent=isArchive(kind(file,source))?'查看内容':'预览';control.setAttribute('aria-label',control.textContent+' '+file.filename);
    control.addEventListener('click',()=>open(file,{source,trigger:control}));return control;
  }
  function close() {if(active)active.close();}
  function open(file,{source='upload',trigger=document.activeElement}={}) {
    const ext=kind(file,source);if(!ext)return;
    close();
    const controller=new AbortController();
    const modal=document.createElement('dialog');modal.className='document-viewer';modal.setAttribute('aria-label','文档预览');
    const header=document.createElement('header');header.className='document-toolbar';
    const title=document.createElement('strong');title.textContent=file.filename;title.title=file.filename;
    const download=document.createElement('a');download.href=url(file,source);download.textContent='下载';download.setAttribute('download','');
    const exit=document.createElement('button');exit.type='button';exit.textContent='×';exit.setAttribute('aria-label','关闭预览');
    header.append(title,download,exit);
    const tools=document.createElement('nav');tools.className='document-controls';tools.setAttribute('aria-label','文档页面与缩放');
    const control=(label,text)=>{const b=document.createElement('button');b.type='button';b.setAttribute('aria-label',label);b.textContent=text;tools.append(b);return b;};
    const prev=control('上一页','‹');const pageLabel=document.createElement('span');tools.append(pageLabel);const next=control('下一页','›');
    if(ext!=='pdf'){prev.hidden=next.hidden=pageLabel.hidden=true;}
    const smaller=control('缩小','−');const zoomLabel=document.createElement('span');tools.append(zoomLabel);const larger=control('放大','＋');const fit=control('适合宽度','适合宽度');
    if(isArchive(ext)){smaller.hidden=zoomLabel.hidden=larger.hidden=fit.hidden=true;}
    const status=document.createElement('p');status.className='document-status';status.setAttribute('role','status');status.textContent='正在载入文档…';
    const content=document.createElement('div');content.className='document-content';
    const hint=document.createElement('small');hint.className='document-hint';hint.textContent=ext==='docx'?'Word 预览的分页可能与桌面版 Word 略有差异。':isArchive(ext)?'选择包内文件查看文本。图片和嵌套压缩包可随原包下载。':'PDF';
    modal.append(header,tools,status,content,hint);document.body.append(modal);document.documentElement.classList.add('document-preview-open');
    let closed=false,loading=null,pdf=null,task=null,frame=null,buffer=null,frameReady=false,wordReady=false,sent=false,timer=null,page=1,scale=1,rendering=false;
    const token=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
    function controls() {prev.disabled=rendering||!pdf||page<=1;next.disabled=rendering||!pdf||page>=pdf.numPages;smaller.disabled=larger.disabled=fit.disabled=rendering||!(pdf||wordReady);pageLabel.textContent=pdf?page+' / '+pdf.numPages:'';zoomLabel.textContent=Math.round(scale*100)+'%';}
    function fail() {if(closed)return;clearTimeout(timer);status.textContent='无法预览这个文档，可以下载后打开。';content.replaceChildren();}
    function finish() {
      if(closed)return;closed=true;controller.abort();clearTimeout(timer);clearTimeout(resizeTimer);task?.cancel();
      const cleanup=loading?.destroy();if(cleanup?.catch)cleanup.catch(()=>{});
      window.removeEventListener('message',message);window.removeEventListener('resize',resize);
      modal.remove();document.documentElement.classList.remove('document-preview-open');
      if(active?.modal===modal)active=null;if(trigger?.isConnected)trigger.focus();
      buffer=null;pdf=null;frame=null;
    }
    function send() {if(!closed&&frameReady&&buffer&&!sent){sent=true;frame.contentWindow.postMessage({type:'private-ai-docx',token,buffer},'*',[buffer]);buffer=null;}}
    function message(event) {
      if(closed||!frame||event.source!==frame.contentWindow||event.origin!=='null'||event.data?.type!=='private-ai-docx'||event.data.token!==token)return;
      if(event.data.status==='ready'){frameReady=true;send();}
      else if(event.data.status==='done'){clearTimeout(timer);wordReady=true;status.textContent='';frame.hidden=false;controls();}
      else if(event.data.status==='error')fail();
    }
    async function render(fitWidth=false) {
      if(closed||!pdf||rendering)return;rendering=true;controls();
      let renderedPage=null;
      try {
        const p=await pdf.getPage(page);renderedPage=p;if(closed)return;
        if(fitWidth)scale=Math.min(2,Math.max(.1,(content.clientWidth-40)/p.getViewport({scale:1}).width));
        const viewport=p.getViewport({scale});
        // One page at a time; cap canvas memory even on high-density screens.
        const ratio=Math.min(window.devicePixelRatio||1,2,Math.sqrt(12000000/(viewport.width*viewport.height)));
        const canvas=document.createElement('canvas');canvas.setAttribute('aria-label','PDF 第 '+page+' 页');
        canvas.width=Math.max(1,Math.floor(viewport.width*ratio));canvas.height=Math.max(1,Math.floor(viewport.height*ratio));
        canvas.style.width=viewport.width+'px';canvas.style.height=viewport.height+'px';
        content.replaceChildren(canvas);task=p.render({canvasContext:canvas.getContext('2d'),viewport,transform:ratio===1?null:[ratio,0,0,ratio,0,0]});
        await task.promise;if(closed)return;status.textContent='';content.scrollTop=0;
      }catch(e){if(e?.name!=='RenderingCancelledException')fail();}
      finally{renderedPage?.cleanup();task=null;rendering=false;if(!closed)controls();}
    }
    let resizeTimer;
    function resize(){clearTimeout(resizeTimer);resizeTimer=setTimeout(()=>{if(!closed&&ext==='pdf')render(true);},160);}
    prev.onclick=()=>{if(!rendering&&page>1){page--;render();}};next.onclick=()=>{if(!rendering&&pdf&&page<pdf.numPages){page++;render();}};
    function zoom(fitWidth=false){if(ext==='pdf')render(fitWidth);else if(wordReady){if(fitWidth)scale=1;frame.contentWindow.postMessage({type:'private-ai-docx',token,action:'zoom',scale},'*');controls();}}
    smaller.onclick=()=>{scale=Math.max(.1,scale/1.25);zoom();};larger.onclick=()=>{scale=Math.min(4,scale*1.25);zoom();};fit.onclick=()=>zoom(true);
    exit.onclick=finish;modal.addEventListener('cancel',e=>{e.preventDefault();finish();});modal.addEventListener('close',finish);
    modal.addEventListener('click',e=>{if(e.target===modal)finish();});
    modal.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();finish();}});
    window.addEventListener('message',message);window.addEventListener('resize',resize);
    active={close:finish,modal};if(typeof modal.showModal==='function')modal.showModal();else modal.setAttribute('open','');exit.focus();controls();
    if(ext==='docx') {
      frame=document.createElement('iframe');frame.className='document-word-frame';frame.title='Word 文档预览';frame.setAttribute('sandbox','allow-scripts');
      frame.referrerPolicy='no-referrer';frame.src='document-frame.php#'+token;frame.hidden=true;content.append(frame);
      timer=setTimeout(fail,90000);
    }
    (async()=>{
      try {
        const headers={};try{const boot=JSON.parse(document.getElementById('app-config').textContent);if(boot.user?.id)headers['X-Account-Id']=boot.user.id;}catch{}
        const target=contentUrl(file,source,ext);
        const options={credentials:'same-origin',headers,signal:controller.signal};
        if (isArchive(ext)) {
          try { await showArchive(target, options, tools, status, content); }
          catch (error) { if (!closed) status.textContent = error.message || '无法读取压缩包。'; }
          return;
        }
        const res=await fetch(target,options);
        if(!res.ok||Number(res.headers.get('Content-Length'))>LIMIT)throw new Error('Unsupported document');
        if(res.headers.get('Content-Type')?.split(';')[0]!==types[ext])throw new Error('Unsupported document');
        buffer=await res.arrayBuffer();if(closed)return;if(!buffer.byteLength||buffer.byteLength>LIMIT)throw new Error('Document too large');
        if(ext==='docx'){send();return;}
        if(!pdfLibrary)pdfLibrary=import('./vendor/pdfjs/pdf.min.js').catch(e=>{pdfLibrary=null;throw e;});
        const library=await pdfLibrary;if(closed)return;
        library.GlobalWorkerOptions.workerSrc=new URL('assets/vendor/pdfjs/pdf.worker.min.js',document.baseURI).href;
        loading=library.getDocument({data:buffer,isEvalSupported:false,useWasm:false,wasmUrl:new URL('assets/vendor/pdfjs/decoders/',document.baseURI).href,cMapUrl:new URL('assets/vendor/pdfjs/cmaps/',document.baseURI).href,cMapPacked:true,standardFontDataUrl:new URL('assets/vendor/pdfjs/standard_fonts/',document.baseURI).href});buffer=null;
        loading.onPassword=()=>{loading.destroy().catch(()=>{});fail();};
        pdf=await loading.promise;if(closed)return;hint.textContent=pdf.numPages+' 页';await render(true);
      }catch(e){if(!closed&&e?.name!=='AbortError')fail();}
    })();
  }
  window.DocumentView={button,open,close};
})();
