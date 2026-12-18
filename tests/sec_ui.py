import sys,re,hmac,hashlib,base64,struct,time
from playwright.sync_api import sync_playwright
U='http://127.0.0.1:8090/'
def otp(s,k=0):
    h=hmac.new(base64.b32decode(s.replace(' ','')),struct.pack('>Q',int(time.time())//30+k),hashlib.sha1).digest();i=h[19]&15;return '%06d'%((struct.unpack('>I',h[i:i+4])[0]&0x7fffffff)%10**6)
with sync_playwright() as p:
    b=p.chromium.launch();c=b.new_context(viewport={'width':1300,'height':900});g=c.new_page();er=[];g.on('pageerror',lambda e:er.append(str(e)));g.on('console',lambda m:er.append(m.text) if m.type=='error' else None)
    g.goto(U);er.clear();g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('.k')
    g.goto(U+'#settings');g.click('.setn nav >> text="Безпека"');g.wait_for_selector('text=Службові файли закриті');er[:]=[e for e in er if '403' not in e];g.screenshot(path='/tmp/x1.png')
    g.click('text="Увімкнути"');g.fill('.dlg input','test-pass-1');g.click('text="Далі"');g.wait_for_selector('.qr');g.wait_for_timeout(200);g.screenshot(path='/tmp/x2.png')
    k=g.locator('.dlg input').nth(0).input_value();g.locator('.dlg input').nth(1).fill(otp(k));g.locator('.dlg .b.p').click();g.wait_for_selector('.codes');g.screenshot(path='/tmp/x3.png');g.click('text="Я зберіг коди"');g.wait_for_selector('text=Запасних кодів лишилося: 8')
    h=b.new_context(viewport={'width':390,'height':800},is_mobile=True,has_touch=True).new_page();h.goto(U);h.fill('#login','admin');h.fill('#pass','test-pass-1');h.click('button.p');h.wait_for_selector('#code');h.screenshot(path='/tmp/x4.png');h.fill('#code',otp(k,1));h.click('button.p');h.wait_for_selector('.k')
    for v,n in (('o1','y1'),('p1','y2'),('money','y3')): h.goto(U+'#'+v);h.wait_for_timeout(700);h.screenshot(path=f'/tmp/{n}.png')
    h.goto(U+'#settings');h.click('.setn nav >> text="Безпека"');h.wait_for_timeout(700);h.screenshot(path='/tmp/y4.png');print('ширше',h.evaluate('document.documentElement.scrollWidth-innerWidth'))
    g.goto(U+'#p1');g.wait_for_selector('.fact');g.screenshot(path='/tmp/x5.png');g.click('text="Етикетка"');g.wait_for_selector('text=Друк етикеток');g.screenshot(path='/tmp/x6.png')
    with c.expect_page() as q: g.click('text="Відкрити для друку"')
    q=q.value;q.wait_for_selector('svg rect, svg path');q.locator('.l').first.screenshot(path='/tmp/x7.png');print('штрихів',q.locator('.l').first.locator('svg *').count());q.pdf(path='/tmp/x8.pdf',prefer_css_page_size=True)
    g.goto(U+'#receipts');print('помилки',er)
