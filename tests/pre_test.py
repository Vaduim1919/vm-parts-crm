exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import subprocess,os
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
A=C('admin','test-pass-1');acc=A.j('boot')['accounts'][0]['id'];ST={s['code']:s['id'] for s in A.j('boot')['statuses'] if s['code']};G=lambda i:A.j('orders.get',id=i);code=lambda i:sql(f'select s.code from orders o join statuses s on s.id=o.status_id where o.id={i}')
A.j('settings.save',np_key='npkey',np_pay='taken',np_acc=str(acc))
B0=dict(client=dict(name='Іван Бондар',phone='0661230001'),items=[dict(name='Шрус',qty=1,price=755.25,cost=400)],ship='np',ship_city='Харків',ship_wh='Відділення 3',pay='cod')
i=A.j('orders.save',**B0,prepay=200,prepay_acc=acc)['id'];o=G(i);ok(float(o['paid'])==200 and o['pays'][0]['note']=='Передоплата','передоплата з новим',o['pays'])
n=sql('select count(*) from orders');ok(A('orders.save',**B0,prepay=900,prepay_acc=acc).status_code==422 and sql('select count(*) from orders')==n,'більша за суму');ok(A('orders.save',**B0,prepay=100).status_code==422 and sql('select count(*) from orders')==n,'без каси не створює')
t='20450000000811';o=G(i);A.j('orders.save',id=i,client=o['client'],items=o['items'],ttn=t);A.j('orders.status',id=i,status_id=ST['sent']);R.post(M+'_tr',json={t:dict(StatusCode=9,RedeliverySum=555)});A.j('np.track');o=G(i);ok(code(i)=='done' and float(o['paid'])==755 and float(o['total'])==755 and float(o['discount'])==0.25,'копійки не тримають',(code(i),o['paid'],o['total']))
i=A.j('orders.save',**B0)['id'];t='20450000000812';o=G(i);A.j('orders.save',id=i,client=o['client'],items=o['items'],ttn=t);A.j('orders.status',id=i,status_id=ST['sent']);R.post(M+'_tr',json={t:dict(StatusCode=9,RedeliverySum=555)});A.j('np.track');ok(code(i)=='taken' and float(G(i)['total'])==755.25,'бракує 200: чекаємо');A.j('orders.pay',id=i,amount=200,account_id=acc,note='Передоплата');ok(code(i)=='done' and float(G(i)['total'])==755,'дописали передоплату → виконано',code(i))
ok(not any(x['n'] for x in A.j('reports.audit')['checks'] if 'касі' in x['title'] or 'товарам' in x['title']),'звірка')
from playwright.sync_api import sync_playwright as PW
with PW() as p:
    b=p.chromium.launch();er=[]
    for nm,w in(('d',1280),('m',390)):
        g=b.new_context(viewport=dict(width=w,height=900),is_mobile=w<400,has_touch=w<400).new_page();g.on('pageerror',lambda e:er.append(str(e)));g.goto(U);g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('main');g.goto(U+'#new');g.wait_for_selector('text=Передоплата');g.locator('input[inputmode=tel]').first.fill('066123%04d'%w);g.locator('[aria-label="Додати товар"]').fill('Килимки');g.keyboard.press('Enter');g.wait_for_timeout(400);g.locator('[aria-label="Ціна продажу"]').fill('1000')
        s=g.locator('section:has(h2:text-is("Передоплата"))');s.locator('input').first.fill('300');g.wait_for_timeout(300);s.scroll_into_view_if_needed();g.screenshot(path=f'/tmp/pr_{nm}.png');g.keyboard.press('Control+Enter');g.wait_for_selector('text=Лишилося 700',timeout=8000);g.locator('section:has(h2:text-is("Оплата")) >> button:text-is("Передоплата")').click();g.wait_for_timeout(400);g.locator('[role=dialog]').last.locator('input').first.fill('100');g.wait_for_timeout(200);g.screenshot(path=f'/tmp/pr_{nm}2.png');g.locator('button:has-text("Записати 100")').click();g.wait_for_selector('text=Лишилося 600')
    ok(not er,'js',er)
print('передоплата: пройдено',N[0],'не пройдено',N[1])
