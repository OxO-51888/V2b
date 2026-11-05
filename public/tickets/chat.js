(function () {
  'use strict';
  const $ = id => document.getElementById(id);
  const params = new URLSearchParams(location.search);
  const ticketId = Number(params.get('id'));
  const scope = params.get('scope') === 'admin' ? 'admin' : params.get('scope') === 'staff' ? 'staff' : 'user';
  const theme = params.get('theme') === 'nini' ? 'nini' : scope !== 'user' ? 'admin' : 'default';
  document.body.dataset.theme = theme;
  const auth = () => localStorage.getItem('authorization') || localStorage.getItem('nini_auth_data') || localStorage.getItem('auth_data') || '';
  const initialAuth = auth();
  let prefix = scope, active = true, timer = 0, busy = false, loading = false, composing = false, composeGuard = false;
  let ticket = null, files = [], edit = null, draftBeforeEdit = '', pending = null, deletion = null, revision = 0, firstLoad = true, draftKey = '';
  const requests = new Set(), rendered = new Map(), images = new Map();
  const date = new Intl.DateTimeFormat('zh-CN', {month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit'});
  if (scope === 'admin') {
    try { prefix = parent.settings.secure_path; } catch (_) { prefix = ''; }
    if (!/^[A-Za-z0-9_-]{1,100}$/.test(prefix || '')) active = false;
  }
  if (!Number.isSafeInteger(ticketId) || ticketId < 1 || !initialAuth) active = false;
  function valid() { return active && initialAuth && auth() === initialAuth; }
  function element(tag, cls, text) { const node = document.createElement(tag); if (cls) node.className = cls; if (text !== undefined) node.textContent = text; return node; }
  function icons(root = document) {
    root.querySelectorAll('i[data-lucide]').forEach(node => {
      const name = node.dataset.lucide, key = name.replace(/(^|-)(\w)/g, (_, dash, letter) => letter.toUpperCase());
      if (window.lucide?.icons[key]) node.replaceWith(lucide.createElement(lucide.icons[key]));
    });
  }
  function button(icon, label, action) {
    const node = element('button', 'icon-button'); node.type = 'button'; node.title = label; node.setAttribute('aria-label', label);
    const symbol = element('i'); symbol.dataset.lucide = icon; node.append(symbol); node.onclick = action; return node;
  }
  function error(text) { $('error').textContent = text || ''; }
  function storeDraft() { if (draftKey && !edit) { try { sessionStorage.setItem(draftKey, $('message').value); } catch (_) {} } }
  function controls() {
    const allowed = valid() && ticket && (edit || ticket.can_reply);
    $('message').disabled = !allowed || busy || !!pending;
    $('message').placeholder = !ticket ? '正在加载…' : edit ? '修改回复内容…' : !ticket.can_reply ? ticket.status ? '此工单已关闭' : '请等待客服回复' : '输入回复内容…';
    $('attach').disabled = !allowed || busy || !!pending || !!edit || files.length >= 2;
    $('send').disabled = !allowed || busy || !!pending || (!$('message').value.trim() && !files.length && !(edit?.attachments?.length));
    $('send').querySelector('span').textContent = busy ? '处理中' : edit ? '保存' : '发送';
    $('send').setAttribute('aria-busy', String(busy));
    $('count').textContent = $('message').value.length + ' / 2000';
    $('editing').hidden = !edit; $('failed').hidden = !pending;
    $('retry').disabled = busy || !valid(); $('discard').disabled = busy;
    $('attachments').querySelectorAll('button').forEach(node => { node.disabled = busy || !!pending; });
  }
  async function api(action, body = null, query = {}, binary = false) {
    if (!valid()) throw new Error('登录已变化，请返回面板重新进入工单');
    const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 25000);
    requests.add(controller);
    const url = '/api/v1/' + prefix + '/ticket/' + action + '?' + new URLSearchParams({id: ticketId, ...query});
    try {
      const multipart = body instanceof FormData;
      const response = await fetch(url, {method:body ? 'POST':'GET', cache:'no-store', credentials:'same-origin', signal:controller.signal,
        headers:{Authorization:initialAuth, Accept:binary ? 'image/*':'application/json', ...(body && !multipart ? {'Content-Type':'application/json'}:{})},
        ...(body ? {body:multipart ? body:JSON.stringify({id:ticketId,...body})}:{})});
      if (!valid()) throw new Error('登录已变化，请重新进入工单');
      if (response.status === 401 || response.status === 403 && action === 'conversation') { stop(); error('登录已失效或没有工单访问权限'); throw new Error('登录已失效或没有工单访问权限'); }
      if (!response.ok) {
        const data = await response.json().catch(() => ({}));
        throw Object.assign(new Error(data.message || '操作失败，请稍后重试'), {status:response.status});
      }
      if (binary) {
        if (!['image/png','image/jpeg'].includes((response.headers.get('Content-Type') || '').split(';')[0])) throw new Error('图片格式无效');
        return response.blob();
      }
      return (await response.json()).data;
    } catch (e) {
      if (e.name === 'AbortError') throw new Error('请求超时，发送结果尚未确认');
      throw e;
    } finally { clearTimeout(timeout); requests.delete(controller); }
  }
  function scrollBottom() { $('messages').scrollTop = $('messages').scrollHeight; $('latest').hidden = true; }
  async function imageURL(message, image) {
    if (!images.has(image.id)) {
      const promise = api('message/image', null, {message_id:message.id,image_id:image.id}, true).then(blob => {
        if (!valid() || !(ticket?.message || []).some(m => (m.attachments || []).some(i => i.id === image.id))) throw new Error('图片已不可用');
        const url = URL.createObjectURL(blob); images.set(image.id, url); return url;
      }).catch(e => {images.delete(image.id); throw e;});
      images.set(image.id, promise);
    }
    return images.get(image.id);
  }
  const observer = new IntersectionObserver(entries => {
    entries.forEach(entry => { if (entry.isIntersecting) { observer.unobserve(entry.target); entry.target.loadImage?.(); } });
  }, {root:$('messages'),rootMargin:'160px'});
  function row(message) {
    const node = element('article', 'message' + (message.is_me ? ' own':'') + (message.deleted_at ? ' deleted':''));
    node.dataset.id = message.id;
    const meta = element('div','meta'); meta.append(element('strong','',message.is_me ? scope === 'user' ? '我':'客服' : scope === 'user' ? '客服':'客户'));
    meta.append(element('time','',date.format(new Date(message.created_at * 1000)) + (message.edited_at && !message.deleted_at ? ' · 已编辑':'')));
    const line = element('div','message-line'), bubble = element('div','bubble');
    bubble.append(element('div','message-text',message.deleted_at ? '消息已删除':message.message));
    const gallery = element('div','message-images');
    (message.attachments || []).forEach(image => {
      const thumb = element('button','image-thumb','加载图片'); thumb.type = 'button'; thumb.title = '查看图片';
      thumb.loadImage = async () => {
        try { const url = await imageURL(message,image); if (!thumb.isConnected || !valid()) return;
          const img = element('img'); img.alt = '工单图片'; img.src = url; thumb.replaceChildren(img);
          thumb.onclick = () => { $('full-image').src = url; $('full-image').style.transform = ''; scale = 1; $('viewer').showModal(); };
        } catch (_) { if (thumb.isConnected) {thumb.textContent='图片加载失败'; thumb.onclick=thumb.loadImage;} }
      };
      gallery.append(thumb); observer.observe(thumb);
    });
    if (gallery.childElementCount) bubble.append(gallery);
    line.append(bubble);
    if (message.can_edit) {
      const actions = element('div','message-actions');
      actions.append(button('pencil','编辑消息',() => beginEdit(message)),button('trash-2','删除消息',() => {if(busy || pending)return; deletion=message; $('confirm-delete').showModal();}));
      line.append(actions);
    }
    node.append(meta,line); icons(node); return node;
  }
  function renderMessages(forceBottom = false) {
    const area = $('messages'), nearBottom = area.scrollHeight - area.scrollTop - area.clientHeight < 70;
    const ids = new Set(), attachmentIDs = new Set();
    let added = false;
    for (const message of ticket.message || []) {
      ids.add(message.id); (message.attachments || []).forEach(image => attachmentIDs.add(image.id));
      const signature = JSON.stringify(message), previous = rendered.get(message.id);
      if (previous?.signature === signature) continue;
      const node = row(message); if (previous) {previous.node.querySelectorAll('.image-thumb').forEach(t=>observer.unobserve(t));previous.node.replaceWith(node);} else {$('list').append(node);added=true;}
      rendered.set(message.id,{signature,node});
    }
    for(const [id,previous] of rendered) if(!ids.has(id)){previous.node.remove(); rendered.delete(id);}
    for(const [id,url] of images) if(!attachmentIDs.has(id) && typeof url === 'string'){URL.revokeObjectURL(url);images.delete(id);}
    if(firstLoad || forceBottom || nearBottom) {requestAnimationFrame(scrollBottom);firstLoad=false;} else if(added) $('latest').hidden=false;
  }
  async function refresh(forceBottom = false) {
    if (loading || !valid() || document.hidden) return;
    loading=true; const requestedRevision=revision;
    try {
      const fresh=await api('conversation');
      if(requestedRevision!==revision)return;
      ticket=fresh;
      renderMessages(forceBottom); controls();
    } catch(e){if(valid())error(e.message);} finally{loading=false;}
  }
  function previewFiles() {
    $('attachments').replaceChildren();
    for(const item of files){const wrap=element('div','attachment'), img=element('img');img.src=item.url;img.alt='待发送图片';
      wrap.append(img,button('x','移除图片',()=>{if(busy||pending)return;URL.revokeObjectURL(item.url);files=files.filter(f=>f!==item);previewFiles();controls();}));$('attachments').append(wrap);}
    icons($('attachments'));
  }
  function addFiles(selected) {
    if(busy||pending||edit||!valid()||!ticket?.can_reply)return;
    error('');
    for(const file of selected){
      if(files.length>=2){error('每条消息最多两张图片');break;}
      if(!['image/png','image/jpeg','image/webp'].includes(file.type)||file.size>5242880){error('请选择不超过 5 MB 的 JPG、PNG 或 WebP 图片');continue;}
      files.push({file,url:URL.createObjectURL(file)});
    }
    previewFiles();controls();
  }
  function beginEdit(message) {
    if(busy||pending||!valid())return;
    if(!edit)draftBeforeEdit=$('message').value;
    edit=message;$('message').value=message.message;controls();$('message').focus();
  }
  function cancelEdit() {edit=null;$('message').value=draftBeforeEdit;draftBeforeEdit='';controls();}
  function notify() {if(parent!==window)parent.postMessage({type:'ticket-conversation-updated',id:ticketId},location.origin);}
  async function submit(submission) {
    if(busy||!valid())return;
    busy=true;error('');controls();
    try {
      const form=new FormData();form.set('id',String(ticketId));form.set('message',submission.text);form.set('client_request_id',submission.key);
      submission.files.forEach(item=>form.append('images[]',item.file,item.file.name));
      await api('reply',form);
      pending=null;revision++;files.forEach(item=>URL.revokeObjectURL(item.url));files=[];$('message').value='';storeDraft();previewFiles();
      await refresh(true);notify();
    } catch(e) {
      if(!valid())return;
      if(e.status && e.status<500){pending=null;error(e.message);await refresh();}
      else{pending=submission;error(e.message);}
    } finally{busy=false;controls();}
  }
  async function send() {
    if(busy||pending||!valid()||!ticket)return;
    const text=$('message').value.trim();
    if(edit){
      if(!text&&!edit.attachments?.length)return;
      busy=true;controls();error('');
      try{await api('message/edit',{message_id:edit.id,revision:edit.revision,message:text});revision++;cancelEdit();await refresh();notify();}
      catch(e){error(e.message);}finally{busy=false;controls();}return;
    }
    if(!ticket.can_reply||(!text&&!files.length))return;
    const key=Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
    await submit({key,text,files:files.slice()});
  }
  $('send').onclick=send;$('retry').onclick=()=>pending&&submit(pending);
  $('discard').onclick=()=>{if(busy)return;pending=null;controls();};
  $('cancel-edit').onclick=()=>{if(!busy)cancelEdit();};
  $('attach').onclick=()=>$('file').click();$('file').onchange=()=>{addFiles(Array.from($('file').files||[]));$('file').value='';};
  $('message').oninput=()=>{storeDraft();controls();};
  $('message').addEventListener('compositionstart',()=>{composing=true;});
  $('message').addEventListener('compositionend',()=>{composing=false;composeGuard=true;setTimeout(()=>{composeGuard=false;},0);});
  $('message').onkeydown=event=>{if(event.key!=='Enter'||event.shiftKey||event.isComposing||composing||composeGuard||event.keyCode===229)return;event.preventDefault();if(!event.repeat)send();};
  $('message').onpaste=event=>{const selected=Array.from(event.clipboardData?.items||[]).filter(x=>x.kind==='file').map(x=>x.getAsFile()).filter(Boolean);if(selected.length){event.preventDefault();addFiles(selected);}};
  $('cancel-delete').onclick=()=>$('confirm-delete').close();
  $('accept-delete').onclick=async()=>{
    if(busy||!deletion||!valid())return;busy=true;$('accept-delete').disabled=true;controls();
    try{await api('message/delete',{message_id:deletion.id,revision:deletion.revision});revision++;if(edit?.id===deletion.id)cancelEdit();$('confirm-delete').close();await refresh();notify();}
    catch(e){error(e.message);$('confirm-delete').close();}finally{busy=false;deletion=null;$('accept-delete').disabled=false;controls();}
  };
  let scale=1;
  $('close-viewer').onclick=()=>$('viewer').close();
  $('viewer-stage').addEventListener('wheel',event=>{event.preventDefault();scale=Math.max(.5,Math.min(4,scale*(event.deltaY<0?1.12:1/1.12)));$('full-image').style.transform='scale('+scale+')';},{passive:false});
  $('latest').onclick=scrollBottom;
  $('messages').onscroll=()=>{if($('messages').scrollHeight-$('messages').scrollTop-$('messages').clientHeight<70)$('latest').hidden=true;};
  function stop(){active=false;clearTimeout(timer);requests.forEach(controller=>controller.abort());observer.disconnect();controls();}
  function loop(){clearTimeout(timer);timer=setTimeout(async()=>{await refresh();if(active)loop();},5000);}
  window.addEventListener('storage',event=>{if(['authorization','auth_data','nini_auth_data'].includes(event.key)&&auth()!==initialAuth){stop();$('list').replaceChildren();error('登录已变化，请重新进入工单');}});
  window.addEventListener('pagehide',()=>{storeDraft();stop();files.forEach(item=>URL.revokeObjectURL(item.url));for(const url of images.values())if(typeof url==='string')URL.revokeObjectURL(url);});
  document.addEventListener('visibilitychange',()=>{if(!document.hidden&&valid())refresh();});
  icons();controls();
  (async()=>{
    if(!active){error('登录信息或工单编号无效，请返回面板重新进入');return;}
    if(crypto.subtle){const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(initialAuth));draftKey='ticket-draft:'+Array.from(new Uint8Array(digest),x=>x.toString(16).padStart(2,'0')).join('')+':'+scope+':'+ticketId;
      try{$('message').value=(sessionStorage.getItem(draftKey)||'').slice(0,2000);}catch(_){} }
    await refresh(true);loop();
  })();
})();
