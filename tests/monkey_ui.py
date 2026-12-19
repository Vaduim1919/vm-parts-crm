# Мавпа: натискає все підряд на комп'ютері й телефоні, ловить збої, вихід за екран, NaN, поля без назви
exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import random,re,collections
from playwright.sync_api import sync_playwright as PW
W_,H_,seed,N_=int(sys.argv[1]),int(sys.argv[2]),int(sys.argv[3]),int(sys.argv[4])
LG,PS=(sys.argv[6],sys.argv[7]) if len(sys.argv)>7 else ('admin','test-pass-1');r=random.Random(seed);E=collections.Counter();last=[];clicks=0
PAGES=['orders','list','ship','buy','stock','prices','counts','receipts','clients','tasks','leads','money','reports','settings','settings','new','o1','o7','o20','o33','c4','c9','p1','p4'];r.shuffle(PAGES);import time;T0=time.time()
SKIP=re.compile('Вийти|Оновити до|Встановити|Завантажити з GitHub|Повернути попередню|Друк|Закрити інші|Видалити пароль')
TXT=['Тест','123','-5','0','99999999','<b>x</b>',"O'Бр\"ієн",'0671112233','']
with PW() as p:
    b=p.chromium.launch();c=b.new_context(viewport=dict(width=W_,height=H_),locale='uk',has_touch=W_<600,is_mobile=W_<600);g=c.new_page()
    note=lambda k:E.update([k+' ← '+' / '.join(last[-3:])])
    g.on('pageerror',lambda e:note('JS: '+str(e)[:160]));g.on('console',lambda m:note('консоль: '+m.text[:140]) if m.type=='error' and 'Failed to load' not in m.text else None)
    g.on('response',lambda x:note(f'{x.status} {x.url[-60:]}') if x.status>=500 or x.status in(400,404) else None);g.on('dialog',lambda d:d.dismiss());c.on('page',lambda q:q!=g and q.close())
    g.goto(U);g.fill('#login',LG);g.fill('#pass',PS);g.click('button.p');g.wait_for_selector('.k')
    def look():
        x=g.evaluate("""()=>{const o=[],w=document.documentElement;if(w.scrollWidth>innerWidth+1){const e=[...document.querySelectorAll('body *')].filter(e=>{const r=e.getBoundingClientRect();return r.width&&r.right>innerWidth+1&&!e.closest('.board,.tw,[style*=overflow]')}).slice(0,2).map(e=>e.tagName+'.'+e.className+':'+(e.textContent||'').slice(0,25));o.push('ширше за екран '+w.scrollWidth+' '+e.join(' | '))}
        const t=document.body.innerText;const m=t.match(/.{0,25}(NaN|undefined|\\[object|Invalid Date|null ₴).{0,15}/);if(m)o.push('текст: '+m[0]);
        for(const i of document.querySelectorAll('input:not([type=hidden]),select,textarea')){if(!i.offsetParent)continue;if(!(i.labels&&i.labels.length)&&!i.getAttribute('aria-label')&&!i.placeholder&&!i.title)o.push('поле без назви: '+(i.closest('section,.dlg,main')?.querySelector('h1,h2')?.innerText||'')+' '+i.type)}
        for(const i of document.querySelectorAll('button,a.b')){if(i.offsetParent&&!i.textContent.trim()&&!i.getAttribute('aria-label')&&!i.title)o.push('кнопка без назви: '+i.outerHTML.slice(0,90))}
        if(innerWidth<600)for(const i of document.querySelectorAll('button,a.b')){const q=i.getBoundingClientRect();if(i.offsetParent&&q.height<30&&q.height>0)o.push('замала кнопка '+Math.round(q.height)+' '+i.className+' '+i.innerText.slice(0,18))}
        if(!document.querySelector('main,.dlg,header'))o.push('порожній екран');return [...new Set(o)]}""")
        for k in x: E.update([k+' @'+g.url.split('#')[-1][:12]])
    for pg in PAGES:
        if time.time()-T0>float(sys.argv[5]): break
        last.append('#'+pg);g.goto(U+'#'+pg);g.reload();g.wait_for_timeout(700);look()
        for k in range(N_):
            try:
                L=g.locator('[role=dialog] button:visible,[role=dialog] input:visible,[role=dialog] select:visible,[role=dialog] [role=button]:visible,.dlg button:visible,.dlg input:visible');n=L.count()
                if not n: L=g.locator('main button:visible,main input:visible,main select:visible,main textarea:visible,main .k:visible,main tr:visible,main summary:visible,main a[href^="#"]:visible,header button:visible,nav button:visible');n=L.count()
                if not n: g.goto(U+'#'+pg);continue
                e=L.nth(r.randrange(n));tag=e.evaluate('e=>e.tagName+":"+(e.type||"")',timeout=800);t=(e.inner_text(timeout=800) or e.get_attribute('aria-label',timeout=800) or tag)[:28].replace('\n',' ')
                if SKIP.search(t): continue
                last.append(t)
                if tag.startswith('SELECT'): o=e.evaluate('e=>[...e.options].map(o=>o.value)');e.select_option(r.choice(o),timeout=800)
                elif tag.startswith('INPUT:') and tag[6:] in('text','search','tel','number',''): e.fill(r.choice(TXT),timeout=800)
                elif tag.startswith('TEXTAREA'): e.fill(r.choice(TXT),timeout=800)
                elif tag=='INPUT:date': e.fill(r.choice(['2026-12-01','','2027-01-05']),timeout=800)
                elif tag in('INPUT:file','INPUT:color','INPUT:password'): continue
                else: e.click(timeout=800)
                clicks+=1;g.wait_for_timeout(110)
                if k%4==0: look()
                if r.random()<.1: g.keyboard.press('Escape')
                if '#' in g.url and r.random()<.07: g.goto(U+'#'+pg);g.wait_for_timeout(250)
                if not g.locator('header').count(): note('зникла шапка');g.goto(U+'#'+pg);g.reload();g.wait_for_timeout(600)
            except Exception as x:
                if 'Timeout' not in str(x) and 'detached' not in str(x): note('драйвер: '+str(x)[:120])
        g.screenshot(path=f'/tmp/m{W_}-{pg}.png')
print(W_,'натискань',clicks,'унікальних зауважень',len(E))
for k,v in E.most_common(70): print(v,k)
