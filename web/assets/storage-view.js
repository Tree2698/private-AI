(() => {
  'use strict';
  function size(bytes){const n=Math.max(0,Number(bytes)||0);return n>=1073741824?(n/1073741824).toFixed(n%1073741824===0?0:2)+' GB':n>=1048576?(n/1048576).toFixed(1)+' MB':n>=1024?Math.ceil(n/1024)+' KB':n+' B';}
  function mount({button,request,onChange=()=>{},isBusy=()=>false,currentChat=()=>null,toast=()=>{}}){
    const dialog=document.createElement('dialog');dialog.className='storage-dialog';dialog.setAttribute('aria-label','账号文件');
    const head=document.createElement('header');head.className='storage-header';const title=document.createElement('h2');title.textContent='文件';
    const close=document.createElement('button');close.type='button';close.textContent='×';close.setAttribute('aria-label','关闭文件管理');head.append(title,close);
    const usage=document.createElement('p');usage.className='storage-usage';const meter=document.createElement('progress');meter.setAttribute('aria-label','账号存储用量');
    const note=document.createElement('p');note.className='storage-note';note.textContent='每个账号 2GB。空间不足时，自动清理修改时间最早的文件。删除文件会保留对话文字。';
    const chats=document.createElement('select');chats.className='storage-conversation';chats.setAttribute('aria-label','按会话查看文件');
    const filters=document.createElement('form');filters.className='storage-filters';
    const search=document.createElement('input');search.type='search';search.maxLength=120;search.placeholder='搜索文件或会话';search.setAttribute('aria-label','搜索文件或会话');
    const source=document.createElement('select');source.setAttribute('aria-label','文件来源');for(const [value,label] of [['all','全部文件'],['upload','上传文件'],['artifact','生成文件']]){const o=document.createElement('option');o.value=value;o.textContent=label;source.append(o);}
    const reload=document.createElement('button');reload.type='submit';reload.textContent='搜索';filters.append(search,source,reload);
    const status=document.createElement('p');status.className='storage-status';status.setAttribute('role','status');
    const list=document.createElement('div');list.className='storage-list';
    const pages=document.createElement('footer');pages.className='storage-pages';const previous=document.createElement('button');previous.type='button';previous.textContent='上一页';const pageLabel=document.createElement('span');const next=document.createElement('button');next.type='button';next.textContent='下一页';pages.append(previous,pageLabel,next);
    dialog.append(head,usage,meter,note,chats,filters,status,list,pages);document.body.append(dialog);
    let serial=0,busy=false,page=1,chatId='';
    function controls(){reload.disabled=source.disabled=search.disabled=chats.disabled=busy;list.querySelectorAll('[data-delete]').forEach(b=>{b.disabled=busy||b.dataset.busy==='true';});}
    function dismiss(){if(busy)return;serial++;if(typeof dialog.close==='function')dialog.close();else dialog.removeAttribute('open');button.focus();}
    async function load(enforce=false){
      const token=++serial;busy=true;controls();status.textContent='正在读取…';previous.disabled=next.disabled=true;
      try{
        const result=enforce?await request('files.php',{method:'POST',data:{action:'enforce'}}):await request('files.php?page='+page+'&query='+encodeURIComponent(search.value.trim())+'&source='+source.value+(chatId?'&chat_id='+encodeURIComponent(chatId):''));
        if(token!==serial||!dialog.open)return;
        if(result.removed_files){toast('已自动清理 '+result.removed_files+' 个较早的文件');await onChange(null);}
        const lastPage=Math.max(1,Math.ceil(result.total/result.page_size));
        if(result.page>lastPage){page=lastPage;return await load();}
        usage.textContent='已用 '+size(result.used_bytes)+' / '+size(result.limit_bytes)+' · '+result.total_files+' 个文件';meter.max=result.limit_bytes;meter.value=result.used_bytes;
        if (Array.isArray(result.groups)) {
          const all=document.createElement('option');all.value='';all.textContent='所有会话';
          chats.replaceChildren(all);
          const titles=new Map();
          for (const group of result.groups) titles.set(group.title,(titles.get(group.title)||0)+1);
          for (const group of result.groups) {
            const option=document.createElement('option');option.value=group.chat_id;
            const suffix=titles.get(group.title)>1?' · '+group.chat_id.slice(0,8):'';
            option.textContent=group.title+suffix+' · '+group.total+' 个文件 · '+size(group.used_bytes);
            chats.append(option);
          }
          chats.value=chatId;
          if (!chats.value) chatId='';
          if (enforce && chatId) return await load();
        }
        list.replaceChildren();
        const sections=new Map();
        for(const file of result.files||[]){
          if(!file||!/^[a-f0-9]{32}$/.test(file.id)||!['upload','artifact'].includes(file.source)||typeof file.filename!=='string')continue;
          const row=document.createElement('article');row.className='storage-file';const info=document.createElement('div');info.className='storage-file-info';
          const name=document.createElement('strong');name.textContent=file.filename;name.title=file.filename;
          const meta=document.createElement('small');const date=new Date(Number(file.modified_at)*1000);
          meta.textContent=(file.source==='upload'?'上传':'生成')+' · '+size(file.size_bytes)+' · '+(Number.isNaN(date.getTime())?'':date.toLocaleString('zh-CN',{hour12:false}));
          info.append(name,meta);
          const actions=document.createElement('div');actions.className='storage-file-actions';
          if(file.available!==false){
            const preview=window.DocumentView?.button(file,file.source);if(preview)actions.append(preview);
            else if(file.source==='upload'&&['image/png','image/jpeg','image/webp'].includes(file.mime)&&window.MessageView){const preview=document.createElement('button');preview.type='button';preview.textContent='预览';preview.onclick=()=>window.MessageView.openImage('api/file.php?id='+file.id,file.filename,preview);actions.append(preview);}
            const download=document.createElement('a');download.textContent='下载';download.setAttribute('download','');download.href='api/download.php?'+(file.source==='upload'?'source=upload&':'')+'id='+file.id;actions.append(download);
          }else{const missing=document.createElement('small');missing.textContent='文件已不可用';actions.append(missing);}
          const remove=document.createElement('button');remove.type='button';remove.textContent='删除';remove.dataset.delete='true';remove.dataset.busy=String(!!file.busy);remove.setAttribute('aria-label','删除 '+file.filename);if(file.busy)remove.title='会话正在生成，结束后可删除';
          remove.onclick=async()=>{
            if(busy||isBusy()){toast('请等当前上传或生成完成后再删除。');return;}
            if(!confirm('确定删除“'+file.filename+'”？文件将无法恢复，聊天文字会保留。'))return;
            busy=true;controls();status.textContent='正在删除…';
            try{await request('files.php',{method:'POST',data:{action:'delete',source:file.source,id:file.id}});await onChange(file);await load();}
            catch(e){status.textContent=e.message;}
            finally{busy=false;controls();}
          };
                    actions.append(remove);row.append(info,actions);
          if (!sections.has(file.chat_id)) {
            const section=document.createElement('section');
            const heading=document.createElement('h3');heading.className='storage-group-title';
            heading.textContent=[...chats.options].find(option=>option.value===file.chat_id)?.textContent || file.chat_title || '对话';
            section.append(heading);list.append(section);sections.set(file.chat_id,section);
          }
          sections.get(file.chat_id).append(row);
        }
        status.textContent=result.cleanup_deferred?'部分文件正在使用，自动清理将在任务结束后继续。':result.total?'按修改时间由新到旧排列':'没有找到文件';page=result.page;pageLabel.textContent=page+' / '+Math.max(1,Math.ceil(result.total/result.page_size));previous.disabled=page<=1;next.disabled=page*result.page_size>=result.total;
      }catch(e){if(token===serial)status.textContent=e.message;}
      finally{if(token===serial){busy=false;controls();}}
    }
    async function open(){if(dialog.open)return;page=1;search.value='';source.value='all';chatId=currentChat()||'';if(typeof dialog.showModal==='function')dialog.showModal();else dialog.setAttribute('open','');await load(true);}
    button.addEventListener('click',open);close.onclick=dismiss;dialog.addEventListener('cancel',e=>{if(busy)e.preventDefault();else serial++;});
    filters.onsubmit=e=>{e.preventDefault();if(!busy){page=1;load();}};source.onchange=()=>{page=1;load();};
    chats.onchange=()=>{chatId=chats.value;page=1;load();};
    previous.onclick=()=>{if(!busy&&page>1){page--;load();}};next.onclick=()=>{if(!busy){page++;load();}};
    return {open,close:dismiss};
  }
  window.StorageView={mount};
})();
