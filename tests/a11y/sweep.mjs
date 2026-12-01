// EA-6 (A-01): the accessibility gate. Every page a signed-out visitor and an HR administrator reach, at 1440 and 390 px,
// in light and dark: axe-core (WCAG 2.2 A/AA) must report no serious or critical violation, every page must answer 200 with
// exactly one h1, no horizontal overflow and a title that names the page. Runs in CI (ci.yml, job a11y) against a seeded copy.
// Local: BASE=http://127.0.0.1:8031 CHANNEL=chrome node tests/a11y/sweep.mjs
import { chromium } from 'playwright';
import { AxeBuilder } from '@axe-core/playwright';
import fs from 'fs';
const BASE=process.env.BASE||'http://127.0.0.1:8031';
const pub=['/','/jobs','/privacy-policy','/terms-of-service','/cookies'];
const priv=['/dashboard','/employees','/employees/create','/employees/1','/employees/1/edit','/leave-requests','/leave-requests/create','/leave-requests/1','/leave-types','/positions','/hiring','/hiring/roles/new','/hiring/candidates','/cases','/cases/new','/payroll','/insights','/schedule','/schedule/swaps','/attendance','/timesheets','/training','/learning','/reviews','/feedback','/plans','/lifecycle','/leaving','/contractors','/policies','/requests','/access','/audit-log','/certifications','/competencies','/me','/my-work','/notifications','/user/profile','/teams/1'];
const shots=new Set((process.env.SHOTS||'').split(',').filter(Boolean));
const out=[]; const b=await chromium.launch(process.env.CHANNEL ? {channel:process.env.CHANNEL} : {});
for (const scheme of ['light','dark']) for (const w of [1440,390]) {
  const c=await b.newContext({viewport:{width:w,height:900},colorScheme:scheme}); const p=await c.newPage(); const errs=[];
  p.on('console',m=>{ if(m.type()==='error') errs.push(m.text().slice(0,160)); });
  async function check(u){ errs.length=0; let s=0; try{ const r=await p.goto(BASE+u,{waitUntil:'networkidle',timeout:45000}); s=r?.status(); }catch(e){ return {u,scheme,w,status:'ERR'}; }
    // Entrance animations start transparent: measure the page as people read it, after they finish.
    await p.evaluate(()=>Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>null))));
    const ov=await p.evaluate(()=>document.documentElement.scrollWidth-document.documentElement.clientWidth);
    let viol=[]; try{ const r=await new AxeBuilder({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']).analyze(); viol=r.violations.filter(v=>['serious','critical'].includes(v.impact)).map(v=>({id:v.id,impact:v.impact,n:v.nodes.length,ex:v.nodes[0]?.html?.slice(0,120)})); }catch(e){ viol=[{id:'axe-error'}]; }
    if (shots.has(u)) await p.screenshot({path:`shot-${scheme}-${w}-${u.replace(/\W+/g,'_')}.png`});
    return {u,scheme,w,status:s,overflow:ov,title:await p.title(),h1:await p.locator('h1').count(),errs:[...errs],viol}; }
  for (const u of pub) out.push(await check(u));
  await p.goto(BASE+'/login'); await p.fill('input[name=email]','test@example.com'); await p.fill('input[name=password]','password');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
  for (const u of priv) out.push(await check(u));
  await c.close();
}
await b.close(); fs.writeFileSync(process.env.OUT||(await import('os')).tmpdir()+'/hr-a11y-results.json',JSON.stringify(out,null,1));
const bad=out.filter(x=>x.viol?.length||x.status!==200||x.overflow>0||x.h1!==1||x.errs?.length);
console.log('states',out.length,'serious/critical-clean',out.filter(x=>!x.viol?.length).length);
const titles={}; out.filter(x=>x.scheme==='light'&&x.w===1440).forEach(x=>titles[x.title]=(titles[x.title]||0)+1);
console.log('duplicate titles',Object.entries(titles).filter(([t,n])=>n>1));
for (const x of bad) console.log(x.scheme,x.w,x.u,x.status,'ovf',x.overflow,'h1',x.h1,JSON.stringify(x.viol),x.errs?.slice(0,1));

const failed=bad.length>0 || Object.entries(titles).some(([t,n])=>n>1) || out.some(x=>x.title==='Dot.HR');
process.exit(failed ? 1 : 0);
