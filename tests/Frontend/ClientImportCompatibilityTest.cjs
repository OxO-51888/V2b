const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const root=process.env.CLIENT_IMPORT_PUBLIC||path.resolve(__dirname,'../../public');
const modern=fs.readFileSync(path.join(root,'theme/NINI/assets/v1/core.js'),'utf8');
const legacy=fs.readFileSync(path.join(root,'theme/default/assets/umi.js'),'utf8');
const platforms=[
 ['windows','Mozilla/5.0 (Windows NT 10.0; Win64; x64)',0],
 ['macos','Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',0],
 ['android','Mozilla/5.0 (Linux; Android 15)',5],
 ['ios','Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',5],
 ['ios','Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15)',5],
 ['linux','Mozilla/5.0 (X11; Linux x86_64)',0],
];
function models(platform,source,title){
 const endpoints=modern.slice(modern.indexOf('  const clientImportEndpoints ='),modern.indexOf('  const richURIs ='));
 const methods=legacy.slice(legacy.indexOf('            subscriptionClients() {'),legacy.indexOf('            renderSubscribeBox() {'));
 const N={safeURL:value=>{try{const u=new URL(value);return ['http:','https:'].includes(u.protocol)?u.href:'';}catch{return '';}}};
 const shared={URL,navigator:{userAgent:platform[1],maxTouchPoints:platform[2]},encodeURIComponent,unescape,btoa:value=>Buffer.from(value,'binary').toString('base64')};
 const S={sub:{subscribe_url:source}},settings={title};
 vm.runInNewContext(endpoints+modern.slice(modern.indexOf('  N.clients ='),modern.indexOf("  N.actions['copy-client-sub']=")),{...shared,N,S,settings});
 const old=vm.runInNewContext('new (class {'+methods+'})()',{...shared,window:{settings,btoa:shared.btoa}});
 old.props={subscribeUrl:source};return {N,old,S};
}
// Matches the released Verge 2.5.10 handler, which takes all text after url=.
function vergeDecode(link){
 const query=new URL(link).search.slice(1);let value=query.slice(query.indexOf('url=')+4).trim();
 for(let i=0;i<2;i++){
  try{new URL(value);break;}catch{}
  const next=decodeURIComponent(value);if(next===value)break;value=next;
 }
 return value;
}
function importedURL(link,client){
 if(client.scheme==='copy')return link.split('#')[0];
 if(client.scheme==='hiddify')return link.slice('hiddify://import/'.length).split('#')[0];
 if(client.scheme==='shadowrocket')return Buffer.from(link.split('sub://')[1].split('?')[0],'base64url').toString('utf8');
 if(client.id==='clash-verge')return vergeDecode(link);
 const value=new URL(link).searchParams.get(client.scheme==='loon'?'nodelist':'url');
 return client.scheme==='v2rayng'?decodeURIComponent(value.replace(/\+/g,' ')):value;
}
function assertTransport(actual,expected,flag){
 const a=new URL(actual),e=new URL(expected);e.hash='';e.searchParams.delete('flag');
 assert.equal(a.searchParams.get('flag'),flag);assert.equal(a.searchParams.getAll('flag').length,1);a.searchParams.delete('flag');
 if(e.pathname==='/proxy'&&e.searchParams.has('url')){
  assertTransport(a.searchParams.get('url'),e.searchParams.get('url'),flag);a.searchParams.delete('url');e.searchParams.delete('url');
 }
 assert.equal(a.origin+a.pathname,e.origin+e.pathname);assert.deepEqual([...a.searchParams].sort(),[...e.searchParams].sort());
}
const sources=[
 'https://sub.example.test/sub?token=fixture%2B%2F%3D',
 'https://sub.example.test/sub?token=fixture&flag=old#old-name',
 'https://sub.example.test/sub?token=fixture%26more%3Da%23fragment%25',
 'http://192.0.2.1:51860/sub?token=fixture+plus',
 'https://[2001:db8::1]:51860/sub?token=fixture',
 'https://192.0.2.1/proxy?url='+encodeURIComponent('https://192.0.2.2/proxy?url='+encodeURIComponent('https://sub.example.test/sub?token=fixture%26safe&flag=old')),
];
const names=['\u4e00\u5143\u673a\u573a.ws','\u6309\u91cf','myurl=notes & A # 100% "<>"',''];
test('complete bundles parse',()=>{new vm.Script(modern);new vm.Script(legacy);});
for(const platform of platforms)for(const source of sources)for(const title of names){
 test(`import compatibility ${platform[0]} ${platform[2]} ${sources.indexOf(source)} ${names.indexOf(title)}`,()=>{
  const {N,old,S}=models(platform,source,title);
  const expectedProtocols={'clash-verge':'clash-verge:','clash-nyanpasu':'clash-nyanpasu:',nekobox:'sn:',surge:platform[0]==='macos'?'surgeconfig:':'surge:'};
  for(const client of N.clients){
   for(const model of [N,old]){
    const link=model.clientURL(client);assert(link);assertTransport(importedURL(link,client),source,client.flag);
    if(client.scheme==='copy')assert.equal(link.split('#')[1],title.startsWith('myurl=')?encodeURIComponent(title):title||'\u8ba2\u9605');
    if(client.scheme==='shadowrocket')assert.equal(link.split('?remark=')[1],encodeURIComponent(title||'\u8ba2\u9605'));
    if(expectedProtocols[client.id])assert.equal(new URL(link).protocol,expectedProtocols[client.id]);
    if(client.id==='clash-verge')assert.equal(new URL(link).searchParams.get('url'),vergeDecode(link));
    if(['clash-verge','clash-nyanpasu','nekobox'].includes(client.id))assert.equal(new URL(link).searchParams.get('name'),title||'\u8ba2\u9605');
   }
   assert.equal(old.clientURL(client),N.clientURL(client));
  }
  assert.equal(S.sub.subscribe_url,source);assert.equal(old.props.subscribeUrl,source);
 });
}
test('name-after-url reproduces Verge regression; name-before-url preserves the URL',()=>{
 const {N}=models(platforms[0],sources[5],names[0]);
 const fixed=N.clientURL('clash-verge'),parsed=new URL(fixed);
 const broken='clash://install-config?url='+encodeURIComponent(parsed.searchParams.get('url'))+'&name='+encodeURIComponent(names[0]);
 assert.notEqual(vergeDecode(broken),parsed.searchParams.get('url'));
 assert.equal(vergeDecode(fixed),parsed.searchParams.get('url'));
});
test('manual platform choice uses Mac Surge without changing iPad detection',()=>{
 const {N}=models(platforms[0],sources[0],names[0]);
 N.clientPlatform='macos';assert.match(N.clientURL('surge'),/^surgeconfig:\/\/\//);
 N.clientPlatform='ios';assert.match(N.clientURL('surge'),/^surge:\/\/\//);
});
