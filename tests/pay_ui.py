exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import json
from playwright.sync_api import sync_playwright as PW
A=C('admin','test-pass-1')
if not A.j('boot')['nv']: A.j('settings.save',nv_on='1',nv_id='2',nv_key=open('/tmp/nv.pem').read(),cb_on='1',cb_key='lic',cb_pin='1234',company='V&M Auto Parts',company_phone='0631112233')
i=A.j('orders.save',client=dict(name='Іван Бондар',phone='0661110055'),items=[dict(name='Килимки в салон EVA',sku='EVA-1',qty=1,price=1450,cost=900),dict(name='Дефлектор капота',sku='DK-2',qty=1,price=750,cost=500)],ship='np',ship_city='Харків',ship_wh='Відділення 3',pay='cod')['id']
E=[]
with PW() as p:
    b=p.chromium.launch();c=b.new_context(viewport=dict(width=1280,height=900),locale='uk');g=c.new_page();g.on('pageerror',lambda e:E.append(str(e)));g.on('console',lambda m:E.append(m.text) if m.type=='error' else None)
    g.goto(U);g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('.k')
    def op(): g.goto(U+'#orders');g.reload();g.wait_for_selector('.k');g.locator('.k:has-text("Бондар")').first.click();g.wait_for_selector('.hop');g.wait_for_timeout(500)
    op();g.screenshot(path='/tmp/u0.png')
    g.click('text=Посилання на оплату');g.wait_for_timeout(400);g.click('text=Передоплата 200');g.screenshot(path='/tmp/u1.png');g.click('text=Створити посилання');g.wait_for_timeout(900);g.screenshot(path='/tmp/u2.png')
    k=A.j('orders.link',id=i)['k'];u=requests.get(U+'pay.php?k='+k,allow_redirects=False).headers['Location']
    q=c.new_page();q.goto(U+'p.php?k='+k);q.screenshot(path='/tmp/u3.png');q.set_viewport_size(dict(width=390,height=844));q.screenshot(path='/tmp/u4.png',full_page=True)
    R.post(M+'_nv',json=dict(id=u.split('/')[-1],status='paid'));requests.post(U+'pay.php',json=dict(id=u.split('/')[-1],status='paid'));q.goto(U+'p.php?k='+k+'&paid=1');q.screenshot(path='/tmp/u5.png',full_page=True)
    A.j('orders.pay',id=i,amount=2000,account_id=1);op();g.locator('text=Видати чек').first.scroll_into_view_if_needed();g.screenshot(path='/tmp/u6.png');g.click('text=Видати чек');g.wait_for_timeout(400);g.screenshot(path='/tmp/u7.png');g.locator('text=/Видати чек на/').click();g.wait_for_timeout(4500);g.screenshot(path='/tmp/u8.png')
    for n,t in(('u9','Онлайн-оплата'),('u10','Чеки')):
        g.goto(U+'#settings');g.reload();g.wait_for_timeout(900);g.locator(f'nav >> text="{t}"').first.click();g.wait_for_timeout(500);g.screenshot(path=f'/tmp/{n}.png',full_page=True)
    print(E)
