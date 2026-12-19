exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
from playwright.sync_api import sync_playwright
A=C('admin','test-pass-1');S={s['code']:s['id'] for s in A.j('boot')['statuses'] if s['code']};sup=A.j('contacts.save',name='Вітол',phone='0671112233',is_supplier=1,is_client=0)['id']
def mk(ph,nm,st,q=1): i=A.j('orders.save',client=dict(name='Іван Бондар',phone=ph),items=[dict(name=nm,sku='VT-10',qty=q,price=890,cost=600,supplier_id=sup)],ship='np',pay='cod')['id'];A.j('orders.status',id=i,status_id=S[st]);return i
mk('0661110001','Вітровики Skoda Octavia A5','sent');mk('0661110002','Вітровики Skoda Octavia A5','sent',2);mk('0661110003','Вітровики Skoda Octavia A5','buy');mk('0661110004','Вітровики Skoda Octavia A5','buy',2)
with sync_playwright() as p:
    b=p.chromium.launch();er=[]
    for n,w,h in(('d',1360,860),('m',390,820)):
        c=b.new_context(viewport={'width':w,'height':h},is_mobile=n=='m',has_touch=n=='m');c.grant_permissions(['clipboard-read','clipboard-write'],origin=U.rstrip('/')) if n=='d' else 0;g=c.new_page();g.on('pageerror',lambda e:er.append(str(e)));g.goto(U);g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('.k');g.goto(U+'#buy');g.wait_for_selector('text=Треба замовити');g.wait_for_timeout(400);g.screenshot(path=f'/tmp/b_{n}.png');print('ширше',g.evaluate('document.documentElement.scrollWidth-innerWidth'))
        if n=='d':
            g.locator('.pan:has(h2:text("Вітол")) >> text=Скопіювати список').first.click();g.wait_for_timeout(200);print(g.evaluate('navigator.clipboard.readText()'));g.locator('button:text("Оприбуткувати")').first.click();g.wait_for_selector('text=Прийняти на склад');g.screenshot(path='/tmp/b_d2.png');g.click('text=Прийняти на склад');g.wait_for_timeout(700);print('лишилось',g.locator('text=Відправлено без приходу').count())
    print(er)
