import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const root=process.env.WT_TEST_ROOT;
assert.ok(root && root.startsWith(process.env.RUNNER_TEMP+'/'));
const base='http://127.0.0.1:8793/webtrees';
const index=base+'/index.php';
const moduleName='_potts_recent_changes_';
const route=(name,params={})=>index+'?'+new URLSearchParams({route:'/webtrees'+name,...params});
const home=name=>route('/tree/'+name);
const cli=(...args)=>execFileSync('php',[path.join(root,'index.php'),...args],{cwd:root,stdio:'inherit'});
const engine=process.env.WT_TEST_DB||'sqlite';
const db=(query,params=[])=>JSON.parse(execFileSync('php',['tests/browser/fixture-db.php',query,JSON.stringify(params)],{encoding:'utf8'}));
const password='fixture-only-role-password-29';
const passwordHash=execFileSync('php',['-r','echo password_hash($argv[1], PASSWORD_DEFAULT);',password],{encoding:'utf8'});
const treeId=name=>Number(db('SELECT gedcom_id FROM wt_gedcom WHERE gedcom_name=?',[name])[0][0]);
const addUser=(name,roles)=>{
 db('INSERT INTO wt_user (user_name,real_name,email,password) VALUES (?,?,?,?)',[name,'Synthetic '+name,name+'@example.invalid',passwordHash]);
 const id=Number(db('SELECT user_id FROM wt_user WHERE user_name=?',[name])[0][0]);
 for(const pref of ['verified','verified_by_admin'])db('INSERT INTO wt_user_setting (user_id,setting_name,setting_value) VALUES (?,?,?)',[id,pref,'1']);
 for(const [tree,role] of Object.entries(roles))db('INSERT INTO wt_user_gedcom_setting (user_id,gedcom_id,setting_name,setting_value) VALUES (?,?,?,?)',[id,treeId(tree),'canedit',role]);
 return id;
};
const person=(xref,name)=>['0 @'+xref+'@ INDI','1 NAME '+name+' /Example/','1 SEX M','1 BIRT','2 DATE 1 JAN 1850','1 DEAT Y'].join('\n');
const header=['0 HEAD','1 SOUR RecentFixture','1 GEDC','2 VERS 5.5.1','2 FORM LINEAGE-LINKED','1 CHAR UTF-8'].join('\n');
const fixture=label=>[header,person('I1',label+'CurrentRecord'),person('I2',label+'PendingRecord'),person('I3',label+'OwnRecord'),person('I4',label+'RejectedRecord'),'0 TRLR',''].join('\n');
function addChange(tree,xref,from,to,status,user){
 db('INSERT INTO wt_change (gedcom_id,xref,old_gedcom,new_gedcom,status,user_id) VALUES (?,?,?,?,?,?)',[treeId(tree),xref,from===null?'':person(xref,from),to===null?'':person(xref,to),status,user]);
}
const browser=await chromium.launch({headless:true});
const contexts=[];
const context=async()=>{
 const c=await browser.newContext();contexts.push(c);
 await c.route('**/*',r=>r.request().url().startsWith(base)?r.continue():r.abort());
 return c;
};
async function login(c,user){
 const p=await c.newPage();
 await p.goto(route('/login'));
 await p.locator('input[name=username]').fill(user);
 await p.locator('input[name=password]').fill(password);
 await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),p.locator('form').filter({has:p.locator('input[name=password]')}).locator('button[type=submit]').first().click()]);
 assert.equal(await p.locator('input[name=password]').count(),0,'Fixture login failed: '+user);
 return p;
}
async function open(p,tree){
 const res=await p.goto(home(tree),{waitUntil:'domcontentloaded'});
 assert.ok(res?.ok(),'Tree page error: '+res?.status()+' '+(await p.locator('body').innerText()).slice(0,1500));
}
async function noDashboard(p,tree,token){
 await open(p,tree);
 assert.equal(await p.locator('.prc-dashboard').count(),0,'Unauthorised dashboard');
 assert.doesNotMatch(await p.content(),new RegExp(token));
}
try{
 const admin=await context();
 const setup=await admin.request.post(index,{form:{
   step:'6',lang:'en-US',dbtype:engine,dbname:'recent_fixture',tblpfx:'wt_',baseurl:base,
   ...(engine==='mysql'?{dbhost:'127.0.0.1',dbport:'3307',dbuser:'fixture',dbpass:process.env.WT_TEST_DB_PASSWORD}:{}),
   wtname:'Fixture Admin',wtuser:'recent-fixture-admin',wtpass:password,wtemail:'admin@example.invalid'
 },maxRedirects:0});
 assert.equal(setup.status(),302,(await setup.text()).slice(0,1000));
 assert.ok(fs.existsSync(path.join(root,'data/config.ini.php')));
 for(const [name,label] of [['recent-target','Target'],['recent-other','Other']]){
   cli('tree',name,'--create','--title='+label+' Synthetic Fixture');
   const ged=path.join(process.env.RUNNER_TEMP,name+'.ged');fs.writeFileSync(ged,fixture(label));cli('tree-import',name,ged);
   db('UPDATE wt_gedcom SET private=0,imported=1 WHERE gedcom_id=?',[treeId(name)]);
 }
 const moduleRows=db('SELECT status FROM wt_module WHERE module_name=?',[moduleName]);
 if(moduleRows.length)db('UPDATE wt_module SET status=? WHERE module_name=?',['enabled',moduleName]);
 else db('INSERT INTO wt_module (module_name,status) VALUES (?,?)',[moduleName,'enabled']);
 for(const name of ['recent-target','recent-other']){
   const id=treeId(name);
   const iface=['Fisharebest','Webtrees','Module','ModuleBlockInterface'].join(String.fromCharCode(92));
   db('DELETE FROM wt_module_privacy WHERE gedcom_id=? AND interface=? AND module_name=?',[id,iface,moduleName]);
   // Deliberately allow the component in webtrees: the module must still
   // enforce its own manager-only content guard.
   db('INSERT INTO wt_module_privacy (gedcom_id,interface,module_name,access_level) VALUES (?,?,?,?)',[id,iface,moduleName,2]);
   db('INSERT INTO wt_block (gedcom_id,location,block_order,module_name) VALUES (?,?,?,?)',[id,'main',0,moduleName]);
 }
 const otherManager=addUser('fixture-other-manager',{'recent-target':'access','recent-other':'admin'});
 const targetManager=addUser('fixture-target-manager',{'recent-target':'admin'});
 const editor=addUser('fixture-editor',{'recent-target':'edit'});
 addUser('fixture-moderator',{'recent-target':'accept'});
 addChange('recent-target','I1','BeforeFirstHistorical','FirstHistorical','accepted',editor);
 addChange('recent-target','I1','FirstHistorical','SecondHistorical','accepted',editor);
 addChange('recent-target','I2','TargetPendingRecord','PendingFixtureToken','pending',editor);
 addChange('recent-target','I3','TargetOwnRecord','OwnFixtureToken','accepted',targetManager);
 addChange('recent-target','I4','TargetRejectedRecord','RejectedFixtureToken','rejected',editor);
 addChange('recent-other','I1','BeforeOther','OtherTreeHistoryToken','accepted',editor);
 const guest=await context();
 await noDashboard(await guest.newPage(),'recent-target','SecondHistorical|PendingFixtureToken|OwnFixtureToken');
 const member=await context();
 const mp=await login(member,'fixture-other-manager');
 await noDashboard(mp,'recent-target','SecondHistorical|PendingFixtureToken|OwnFixtureToken');
 await open(mp,'recent-other');
 const other=mp.locator('.prc-dashboard');
 await other.waitFor({state:'attached'});
 assert.match(await other.innerText(),/OtherTreeHistoryToken/);
 assert.doesNotMatch(await other.innerText(),/SecondHistorical|PendingFixtureToken/);
 for(const username of ['fixture-editor','fixture-moderator']){
   const p=await login(await context(),username);
   await noDashboard(p,'recent-target','SecondHistorical|PendingFixtureToken|OwnFixtureToken');
 }
 const p=await login(await context(),'fixture-target-manager');
 await open(p,'recent-target');
 const dash=p.locator('.prc-dashboard');
 await dash.waitFor({state:'attached'});
 const text=await dash.innerText();
 assert.match(text,/FirstHistorical/);
 assert.match(text,/SecondHistorical/);
 assert.match(text,/PendingFixtureToken/);
 assert.doesNotMatch(text,/OwnFixtureToken|RejectedFixtureToken|OtherTreeHistoryToken/);
 // Each accepted history row uses its own historical title, but both link
 // to the current record; neither can contaminate the current record cache.
 const rows=dash.locator('.prc-row');
 assert.equal(await rows.count(),3);
 for(const name of ['FirstHistorical','SecondHistorical']){
   const row=rows.filter({has: p.locator('a.fw-semibold').filter({hasText:new RegExp('^'+name+' Example$')})});
   assert.equal(await row.count(),1,'Distinct historical snapshot '+name);
   const href=await row.locator('a.fw-semibold').getAttribute('href');
   assert.match(decodeURIComponent(href),/TargetCurrentRecord/i);
 }
 await dash.locator('.prc-status-filter').selectOption('pending');
 assert.equal(await dash.locator('.prc-row:visible').count(),1);
 await dash.locator('.prc-status-filter').selectOption('');
 await dash.locator('.prc-search').fill('SecondHistorical');
 assert.equal(await dash.locator('.prc-row:visible').count(),1);
 const block=Number(db('SELECT block_id FROM wt_block WHERE gedcom_id=? AND module_name=?',[treeId('recent-target'),moduleName])[0][0]);
 for(const setting of ['include_self','show_rejected'])db('INSERT INTO wt_block_setting (block_id,setting_name,setting_value) VALUES (?,?,?)',[block,setting,'1']);
 await open(p,'recent-target');
 assert.match(await dash.innerText(),/OwnFixtureToken/);
 assert.match(await dash.innerText(),/RejectedFixtureToken/);
 await noDashboard(p,'recent-other','OtherTreeHistoryToken');
 console.log('PASS '+engine+' manager-only dashboard; guest/member/editor/moderator denial, tree isolation, historical snapshot titles, current links, status/search and settings');
}finally{
 for(const c of contexts)await c.close();
 await browser.close();
}
