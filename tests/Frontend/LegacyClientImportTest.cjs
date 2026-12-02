const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const modern = fs.readFileSync(path.join(root, 'public/theme/NINI/assets/v1/core.js'), 'utf8');
const legacy = fs.readFileSync(path.join(root, 'public/theme/default/assets/umi.js'), 'utf8');
const platforms = [
    ['windows','Mozilla/5.0 (Windows NT 10.0; Win64; x64)',0],
    ['macos','Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',0],
    ['android','Mozilla/5.0 (Linux; Android 15)',5],
    ['ios','Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',5],
    ['ios','Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15)',5],
    ['linux','Mozilla/5.0 (X11; Linux x86_64)',0],
    ['windows','unknown',0],
];
const endpoints = modern.slice(modern.indexOf('  const clientImportEndpoints ='),modern.indexOf('  const richURIs ='));
const methods = legacy.slice(legacy.indexOf('            subscriptionClients() {'),legacy.indexOf('            renderSubscribeBox() {'));
assert.ok(methods.includes('clientURL(client)'));
const json = value => JSON.parse(JSON.stringify(value));
function models(platform, source, title) {
    const navigator = {userAgent:platform[1],maxTouchPoints:platform[2]};
    const settings = {title}, S = {sub:{subscribe_url:source}};
    const N = {safeURL: value=>{try {const u=new URL(value);return ['http:','https:'].includes(u.protocol)?u.href:'';}catch{return '';}}};
    const shared = {URL,navigator,encodeURIComponent,unescape,btoa:value=>Buffer.from(value,'binary').toString('base64')};
    vm.runInNewContext(endpoints+modern.slice(modern.indexOf('  N.clients ='),modern.indexOf("  N.actions['copy-client-sub']=")),{...shared,N,S,settings});
    const old = vm.runInNewContext('new (class {'+methods+'})()',{...shared,window:{settings,btoa:shared.btoa}});
    old.props = {subscribeUrl:source};
    return {N,old};
}
const names = ['\u4e00\u5143\u673a\u573a','\u6309\u91cf','OvO','Clash','A & B # 100% "<>"',''];
const sources = [
    'https://sub.example.test/path?token=fixture%2B%2F%3D',
    'https://sub.example.test/path?token=fixture&flag=old#old-name',
    'https://sub.example.test/path',
    'http://192.0.2.1:51860/sub?token=fixture',
    'https://[2001:db8::1]:51860/sub?token=fixture',
    'https://192.0.2.1/proxy?url=https%3A%2F%2Fsub.example.test%2Fpath%3Ftoken%3Dfixture%2526safe',
    'https://192.0.2.1/proxy?url=https://sub.example.test/path?token=fixture',
    'https://192.0.2.1/proxy?url='+encodeURIComponent('https://192.0.2.2/proxy?url='+encodeURIComponent('https://sub.example.test/path?token=fixture&flag=old')),
];

test('complete legacy bundle parses',()=>new vm.Script(legacy));
for (const platform of platforms) {
    test('same client list and icon artwork: '+platform.join('/'),()=>{
        const {N,old}=models(platform,sources[0],names[0]);
        assert.equal(N.clientPlatform,platform[0]);
        const expected=N.clientPlatforms.find(p=>p.id===platform[0]).clients.map(id=>N.clients.find(c=>c.id===id));
        assert.deepEqual(json(old.subscriptionClients()),json(expected));
        for(const client of expected){
            const name=client.icon+'.png';
            assert.deepEqual(fs.readFileSync(path.join(root,'public/theme/default/assets/images/clients',name)),fs.readFileSync(path.join(root,'public/theme/NINI/assets/clients',name)));
        }
    });
    for (const [index,source] of sources.entries()) for (const name of names) {
        test(`legacy import matches modern ${platform[0]} ${platform[2]} ${index} ${name}`,()=>{
            const {N,old}=models(platform,source,name);
            for(const client of old.subscriptionClients()){
                assert.equal(old.clientURL(client),N.clientURL(client),client.id);
                assert.ok(old.clientURL(client));
                assert.equal(old.props.subscribeUrl,source);
            }
        });
    }
}

function subscriptionFromImport(link, client) {
    if(client.scheme==='copy')return link.split('#')[0];
    if(client.scheme==='hiddify')return link.slice('hiddify://import/'.length).split('#')[0];
    if(client.scheme==='shadowrocket')return Buffer.from(link.split('sub://')[1].split('?')[0],'base64url').toString('utf8');
    const url = new URL(link);
    const value = url.searchParams.get(client.scheme==='loon'?'nodelist':'url');
    return client.scheme==='v2rayng'?decodeURIComponent(value):value;
}
test('all client formats reach the nested subscription and preserve its token',()=>{
    const {N,old}=models(platforms[0],sources[7],names[4]);
    for(const client of N.clients){
        let current=new URL(subscriptionFromImport(old.clientURL(client),client));
        for(let depth=0;depth<3;depth++){
            assert.equal(current.searchParams.get('flag'),client.flag);
            if(current.pathname!='/proxy')break;
            current=new URL(current.searchParams.get('url'));
        }
        assert.equal(current.hostname,'sub.example.test');
        assert.equal(current.searchParams.get('token'),'fixture');
        assert.equal(current.searchParams.getAll('flag').length,1);
    }
});
test('invalid inputs never become import links',()=>{
    for(const source of ['', 'javascript:alert(1)','data:text/plain,x','https://','https://192.0.2.1/proxy?url=javascript:alert(1)']){
        const {old}=models(platforms[0],source,names[0]);
        for(const client of old.subscriptionClients())assert.equal(old.clientURL(client),'');
    }
    let source=sources[0];for(let i=0;i<5;i++)source='https://192.0.2.1/proxy?url='+encodeURIComponent(source);
    const {old}=models(platforms[0],source,names[0]);
    for(const client of old.subscriptionClients())assert.equal(old.clientURL(client),'');
});
test('row actions import once or copy without launching an unsupported scheme',()=>{
    const copied=[],navigated=[],notices=[];
    const window={settings:{title:names[0]},btoa:value=>Buffer.from(value,'binary').toString('base64'),location:{set href(value){navigated.push(value);}}};
    const render=legacy.slice(legacy.indexOf('            renderSubscribeBox() {'),legacy.indexOf('            render() {',legacy.indexOf('            renderSubscribeBox() {')));
    const old=vm.runInNewContext('new (class {'+methods+render+'})()',{
        URL,window,navigator:{userAgent:platforms[0][1],maxTouchPoints:0},encodeURIComponent,unescape,
        c:{a:{createElement:(type,props,...children)=>({type,props:props||{},children:children.flat()})}},
        v:{a:{oneClickSubscribe:'list',item:'item'}},f:()=>value=>copied.push(value),
        a:{a:{success:value=>notices.push(value)}},p:{formatMessage:({id})=>id},i:{a:'button'},y:{router:{}}
    });
    old.props={subscribeUrl:sources[5]};
    const tree=old.renderSubscribeBox();
    const rows=tree.children.filter(row=>row.props?.['data-subscription-client']);
    assert.equal(rows.length,6);
    for(const row of rows){
        const client=old.subscriptionClients().find(c=>c.id===row.props['data-subscription-client']);
        row.props.onClick();
        assert.equal(client.scheme==='copy'?copied.at(-1):navigated.at(-1),old.clientURL(client));
    }
    assert.equal(copied.length,1);assert.equal(navigated.length,5);assert.equal(notices.length,1);
});
