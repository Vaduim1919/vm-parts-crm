import sys
exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
from playwright.sync_api import sync_playwright
A=C('admin','test-pass-1')
A.j('settings.save',np_key='npkey',np_sender='snd',np_contact='cnt',np_phone='0631112233',np_city='В',np_city_ref='city-vn',np_wh='1',np_wh_ref='wh1',sources=['Prom','OLX','Instagram','Телефон'])
def mk(nm,ph,city,wh,ship='np',note=''):
    i=A.j('orders.save',client=dict(name=nm,phone=ph),items=[dict(product_id=1,name='Вітровики Skoda Octavia A5',sku='X',qty=1,price=890,cost=600)],ship=ship,pay='cod',ship_city=city,ship_wh=wh,note=note)['id'];A.j('orders.status',id=i,status_id=[s['id'] for s in A.j('boot')['statuses'] if s['code']=='pack'][0]);return i
mk('Іван Бондар','0661110001','','Чернівці НП11');mk('Олена Шевчук','0661110002','Вінниця','відділення 35','np','Подзвонити перед відправкою');mk('Сергій','0661110003','Харків','нп 3');mk('Тарас Гнатюк','0661110004','Іванівка','нп 1');mk('Андрій Лис','0661110005','','Самовивіз')
ok2=[]
with sync_playwright() as p:
    b=p.chromium.launch();er=[]
    for nm,w,h in(('d',1360,860),('m',390,820)):
        g=b.new_context(viewport={'width':w,'height':h},is_mobile=nm=='m',has_touch=nm=='m').new_page();g.on('pageerror',lambda e:er.append(str(e)));g.goto(U);g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('.k')
        g.goto(U+'#ship');g.wait_for_selector('text=Потрібна ТТН');g.wait_for_timeout(1800);g.screenshot(path=f'/tmp/q_{nm}1.png');print('ширше',g.evaluate('document.documentElement.scrollWidth-innerWidth'))
        if nm=='d':
            g.click('button:has-text("Створити ТТН (")');g.wait_for_selector('text=ТТН готові');g.wait_for_timeout(600);g.click('text=Створити реєстр');g.wait_for_selector('a:has-text("Реєстр №")');g.screenshot(path='/tmp/q_d2.png')
            g.goto(U+'#new');g.click('text=Вставити з чату');g.fill('.it0 textarea','Коваленко Андрій 050 777 88 99\nЧернівці НП 11\nвітровики Octavia A5');g.screenshot(path='/tmp/q_d3.png');g.click('text=Розкласти по полях');g.wait_for_selector('text=Розкладено по полях');g.click('.fl >> text="OLX"');g.locator('[aria-label="Додати товар"]').fill('олива');g.wait_for_selector('.dd button');g.keyboard.press('Enter');g.wait_for_timeout(200);g.screenshot(path='/tmp/q_d4.png')
            g.keyboard.press('Control+Enter');g.wait_for_selector('.dr >> text=Коментарі');g.wait_for_timeout(500);print('крок',g.locator('.step button').inner_text(),g.locator('.dr select').first.input_value());g.keyboard.press('Escape');g.wait_for_timeout(300)
            g.goto(U+'#orders');g.wait_for_selector('.k');k=g.locator('.cl0').nth(0).locator('.k').first;k.locator('.nx').click();g.wait_for_selector('.toast button');g.click('.toast button');g.wait_for_selector('text=Повернуто');g.locator('.cl0').nth(0).locator('.k').first.click();g.wait_for_selector('.hop');g.screenshot(path='/tmp/q_d5.png');t=g.locator('.dr h1').inner_text();g.click('[aria-label="Наступне замовлення"]');g.wait_for_timeout(500);print(t,'→',g.locator('.dr h1').inner_text());g.keyboard.press('Escape')
        else:
            g.goto(U+'#orders');g.wait_for_selector('.k');g.locator('.k').first.click();g.wait_for_selector('.hop');g.wait_for_timeout(400);g.screenshot(path='/tmp/q_m2.png');g.goto(U+'#new');g.wait_for_timeout(400);g.screenshot(path='/tmp/q_m3.png')
    print(er)
