(() => {
  'use strict';
  const origin=new URL(location.href).origin,token=location.hash.slice(1);
  if(!/^[a-f0-9]{32}$/.test(token)||parent===window)return;
  const root=document.getElementById('document');let started=false,zoom=1;
  function notify(status){parent.postMessage({type:'private-ai-docx',token,status},origin);}
  function fit(){root.style.zoom='1';const page=root.querySelector('section.docx');if(page)root.style.zoom=String(zoom*Math.min(1,Math.max(.1,(window.innerWidth-32)/page.getBoundingClientRect().width)));}
  window.addEventListener('resize',fit);
  window.addEventListener('message',async event=>{
    if(event.source!==parent||event.origin!==origin||event.data?.type!=='private-ai-docx'||event.data.token!==token)return;
    if(event.data.action==='zoom'&&started){const scale=event.data.scale;if(typeof scale==='number'&&Number.isFinite(scale)&&scale>=.1&&scale<=4){zoom=scale;fit();}return;}
    if(started)return;
    const data=event.data.buffer;if(!(data instanceof ArrayBuffer)||!data.byteLength||data.byteLength>48*1024*1024)return;
    started=true;
    try{
      await docx.renderAsync(data,root,document.getElementById('styles'),{className:'docx',renderAltChunks:false,renderComments:false,renderHeaders:true,renderFooters:true,renderFootnotes:true,renderEndnotes:true,ignoreLastRenderedPageBreak:false,useBase64URL:true});
      // Document hyperlinks stay inert inside this preview.
      root.querySelectorAll('a').forEach(a=>{a.removeAttribute('href');a.removeAttribute('target');});
      fit();notify('done');
    }catch{root.replaceChildren();notify('error');}
  });
  notify('ready');
})();
