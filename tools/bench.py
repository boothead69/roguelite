import json, sys, time, statistics
from playwright.sync_api import sync_playwright
T=float(sys.argv[1]) if len(sys.argv)>1 else 15
REPS=int(sys.argv[2]) if len(sys.argv)>2 else 2
JS = """
([setup, scen, T, syn]) => {
  const H = window.__horda; H.setDanger(0); H.newGame();
  const P = H.P; P.skills = {};
  P.crit = 0; P.miss = 0; P.critDmg = 1; P.evade = 0; P.shield = 0; P.maxHp = 1e12; P.hp = 1e12; P.regen = 0;
  for (const [id, l] of setup) H.giveSkill(id, l);
  H.recalcSyn();
  const dt = 1/30;
  H.step(0.001); H.enemies.length = 0;
  const dm = [];
  const mk = (t, x, y) => { const e = H.spawn(t, x, y); e.hp = e.maxHp = 1e12; e.spd = 0; e.dmg = 0; e.dummy = true; e.ox = e.x; e.oy = e.y; dm.push(e); };
  if (scen === 'pack') for (let i = 0; i < 30; i++) { const a = i / 30 * Math.PI * 2, r = 80 + (i % 3) * 60; mk('esqueleto', Math.cos(a) * r, Math.sin(a) * r); }
  else mk('gargantua', 120, 0);
  const n = Math.round(T / dt);
  for (let i = 0; i < n; i++) {
    P.hp = 1e12; P.inv = 0;
    if (!syn) P.syn = {};
    H.step(dt);
    for (let k = H.enemies.length - 1; k >= 0; k--) if (!H.enemies[k].dummy) H.enemies.splice(k, 1);
    for (const e of dm) { e.x = e.ox; e.y = e.oy; e.kx = 0; e.ky = 0; e.dead = false; }
    H.gems.length = 0;
  }
  return dm.reduce((a, e) => a + (e.maxHp - e.hp), 0) / T;
}
"""
with sync_playwright() as p:
    b=p.chromium.launch(); pg=b.new_page(viewport={'width':800,'height':600}); errs=[]
    pg.on('pageerror',lambda x:errs.append(str(x)))
    pg.goto('file:///home/claude/horda/dist.html'); time.sleep(1.2)
    pg.click('#startBtn'); time.sleep(.3); pg.click('#goBtn'); time.sleep(.8)
    info=pg.evaluate("({sk:Object.keys(window.__horda.SK).filter(k=>window.__horda.SK[k].evoReq!==undefined), neu:Object.keys(window.__horda.NEW_SK), syn:window.__horda.SYN.map(s=>[s.id,s.a,s.b,s.name])})")
    skills=info['sk']; new=set(info['neu'])
    def run(setup, scen, syn=True):
        return statistics.mean(pg.evaluate(JS,[setup,scen,T,syn]) for _ in range(REPS))
    out={'skills':{}, 'syn':{}, 'new':sorted(new)}
    t0=time.time()
    for sid in skills:
        out['skills'][sid]={}
        for lv in (1,3,5,6):
            out['skills'][sid][lv]={sc:run([[sid,lv]],sc) for sc in ('pack','boss')}
        print(sid, {lv:round(out['skills'][sid][lv]['pack']) for lv in (1,3,5,6)}, flush=True)
    for sid,a,bb,name in info['syn']:
        on={sc:run([[a,5],[bb,5]],sc,True) for sc in ('pack','boss')}
        off={sc:run([[a,5],[bb,5]],sc,False) for sc in ('pack','boss')}
        out['syn'][sid]={'name':name,'on':on,'off':off}
        print('SYN',name,{sc:round(on[sc]/max(1,off[sc])*100-100) for sc in on}, flush=True)
    json.dump(out,open('/tmp/bench.json','w'),indent=1)
    print('done %.0fs'%(time.time()-t0), 'errors', errs[:3]); b.close()
