import sys
from playwright.sync_api import sync_playwright
with sync_playwright() as p:
    b=p.chromium.launch();
    for nm,w,h in (('d',1440,860),('m',390,800)):
        c=b.new_context(viewport={'width':w,'height':h},has_touch=nm=='m',is_mobile=nm=='m');g=c.new_page();er=[]
        g.on('console',lambda m:er.append(m.text) if m.type=='error' else None);g.on('pageerror',lambda e:er.append(str(e)))
        g.goto('http://127.0.0.1:8090/');g.wait_for_selector('#login');g.screenshot(path=f'/tmp/s_{nm}_login.png');er.clear()
        g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('.k')
        for v in sys.argv[1:] or ['orders','list','buy','stock','receipts','clients','leads','money','reports','settings','o1','new','p1','c4']:
            g.goto('http://127.0.0.1:8090/#'+v);g.wait_for_timeout(650);g.screenshot(path=f'/tmp/s_{nm}_{v}.png')
            ov=g.evaluate('document.documentElement.scrollWidth-innerWidth')
            if ov>0: print('ширше екрана',nm,v,ov)
        if er: print(nm,er[:5])
