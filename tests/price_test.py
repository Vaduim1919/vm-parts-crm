exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import subprocess,http.server,threading,io,zipfile,json,re
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
A=C('admin','test-pass-1');s1=A.j('contacts.save',name='BEG AUTO',is_supplier=1,is_client=0)['id'];s2=A.j('contacts.save',name='Бусмаркет',is_supplier=1,is_client=0)['id']
def up(c,data,name='p.csv'): return c.s.post(U+'api.php?a=prices.upload',files={'file':(name,data)},headers={'X-CRM':c.h['X-CRM']} if hasattr(c,'h') else {'X-CRM':c.j('boot')['csrf']})
csv='Прайс-лист BEG AUTO;;;;\n;;;;\nКод товару;Найменування;Бренд;Ціна опт, грн;Залишок\n809-830;Амортизатор багажника Mazda 323;BEG;464,60;3\nMDR-111 BT;Автомагнітола 1DIN;Cyclone;1 399,50;>10\nIS 90;Акумулятор ISTA 90;ISTA;3309,2;немає\n;без коду;;5;1\nZZ;нуль;;0;1\n'.encode('cp1251')
d=up(A,csv).json();ok(d['head'][0]=='Код товару' and d['map']=={'sku':0,'name':1,'price':3,'qty':4},'колонки',d.get('map'))
r=A.j('prices.save',supplier_id=s1,id=d['id'],map=d['map'],skip=d['skip'],rate=1);ok(r['n']==3,'рядки',r);m=A.j('prices.find',skus=['809 830','mdr111bt','IS90','нема'])['map'];ok(float(m['809 830'][0]['price'])==464.6 and m['809 830'][0]['avail']=='3 шт' and int(m['mdr111bt'][0]['has'])==1 and int(m['IS90'][0]['has'])==0,'пошук за артикулом',m)
xml='<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE yml_catalog SYSTEM "shops.dtd"><yml_catalog><shop><offers><offer id="1" available="true"><price>450</price><vendorCode>809830</vendorCode><name>Амортизатор</name><name_ua>Амортизатор кришки</name_ua></offer><offer id="2" available="false"><price>100</price><vendorCode>NEW-1</vendorCode><name><![CDATA[Патрубок <b>Honda</b>]]></name><quantity_in_stock>0</quantity_in_stock></offer><offer id="3"><price>1</price></offer></offers></shop></yml_catalog>'
d=up(A,xml.encode(),'p.xml').json();ok(d['xml'] and len(d['sample'])==2 and d['sample'][0]['name']=='Амортизатор кришки','xml',d);A.j('prices.save',supplier_id=s2,id=d['id'],rate=0.9);m=A.j('prices.find',skus=['809-830'])['map']['809-830'];ok([float(x['price']) for x in m]==[405,464.6],'знижка й порядок',m)
ok(up(A,b'<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><x><offer><vendorCode>&a;</vendorCode><price>1</price></offer></x>','x.xml').status_code==422,'XXE');ok(up(A,b'one').status_code==422,'порожній')
z=A.j('products.suggest',q='Патрубок',px=1);ok(len(z)==1 and z[0]['px']==1 and float(z[0]['cost'])==90,'товар із прайсу в пошуку',z);ok(A.j('products.suggest',q='Патрубок')==[],'без px')
for u in('http://127.0.0.1:3307/','http://localhost/','file:///etc/passwd','http://169.254.169.254/latest','http://[::1]/','https://10.0.0.1/x','gopher://x/'): ok(A('prices.url',url=u).status_code==422,'SSRF '+u)
body={'d':xml.encode(),'c':200};
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(s):
        if s.path=='/r': s.send_response(302);s.send_header('Location','http://127.0.0.1:8098/p');s.end_headers();return
        s.send_response(body['c']);s.send_header('Content-Length',str(len(body['d'])));s.end_headers();s.wfile.write(body['d'])
    def log_message(s,*a): pass
threading.Thread(target=http.server.ThreadingHTTPServer(('127.0.0.1',8098),H).serve_forever,daemon=True).start()
cf='/home/claude/test/domains/vm/public_html/crm/app/config.php';t=open(cf).read();open(cf,'w').write(t.replace("return array (","return array ( 'price_local'=>1,",1));import time;time.sleep(3)
d=A.j('prices.url',url='http://127.0.0.1:8098/r');A.j('prices.save',supplier_id=s2,id=d['id'],rate=1,url='http://127.0.0.1:8098/r');body['d']=xml.replace('450','470').encode();cron=lambda:(sql("update settings set v='0' where k='job_prices'"),subprocess.run('cd /home/claude/test/domains/vm/public_html/crm && php cron.php',shell=True));cron();g=lambda:[float(x['price']) for x in A.j('prices.find',skus=['809830'])['map']['809830'] if int(x['supplier_id'])==s2][0];ok(g()==470,'оновився сам',g())
body['c']=500;cron();x=[y for y in A.j('prices.list')['src'] if int(y['supplier_id'])==s2][0];ok(x['err'] and g()==470,'збій лишає старі ціни',x);body['c']=200;body['d']=b'<?xml version="1.0"?><shop></shop>';cron();ok(g()==470,'порожній прайс не стирає')
A.j('users.save',login='zero',name='Нуль',role='manager',perms=['stock'],active=1,**{'pass':'Veselka-Dub-7719'});Z=C('zero','Veselka-Dub-7719');zz=(Z('prices.list').status_code,Z.j('prices.find',skus=['809830']),Z.j('products.suggest',q='Патрубок',px=1));ok(zz[0]!=200 and not zz[1]['map'] and zz[2]==[],'без права прибутку цін не видно',zz)
big='sku;name;price;qty\n'+''.join(f'K{i};Товар {i};{i%900+1};{i%3}\n' for i in range(120000));t0=time.time();body['d']=big.encode();d=A.j('prices.url',url='http://127.0.0.1:8098/p');n=A.j('prices.save',supplier_id=s1,id=d['id'],map=d['map'],skip=d['skip'],rate=1)['n'];t1=time.time()-t0;t0=time.time();A.j('prices.list',q='Товар 777');print('120 тис. рядків: %.1f с, пошук %.2f с'%(t1,time.time()-t0));ok(n==120000,'великий',n)
from playwright.sync_api import sync_playwright as PW
d=up(A,csv).json();A.j('prices.save',supplier_id=s1,id=d['id'],map=d['map'],skip=d['skip'],rate=1);A.j('settings.save',markup=[dict(to=0,pct=30)])
with PW() as p:
    b=p.chromium.launch();er=[]
    for nm,w in(('d',1280),('m',390)):
        g=b.new_context(viewport=dict(width=w,height=900),is_mobile=w<400,has_touch=w<400).new_page();g.on('pageerror',lambda e:er.append(str(e)));g.goto(U);g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('main')
        g.goto(U+'#prices');g.wait_for_selector('text=BEG AUTO');g.screenshot(path=f'/tmp/px_{nm}1.png');g.click('text=Додати прайс');g.locator('input[type=file]').set_input_files({'name':'a.csv','mimeType':'text/csv','buffer':csv});g.wait_for_selector('text=Звірте колонки');g.screenshot(path=f'/tmp/px_{nm}2.png');g.keyboard.press('Escape')
        g.goto(U+'#new');g.locator('input[inputmode=tel]').first.fill('0661237%03d'%(w%999));a=g.locator('[aria-label="Додати товар"]');a.fill('Амортизатор');g.wait_for_selector('.dd button');g.wait_for_timeout(300);a.scroll_into_view_if_needed();g.screenshot(path=f'/tmp/px_{nm}3.png');g.locator('.dd button').first.click();g.wait_for_selector('.px .chip');g.locator('.px .chip').last.click();g.wait_for_timeout(300);g.locator('.px').scroll_into_view_if_needed();g.screenshot(path=f'/tmp/px_{nm}4.png');print('ціна',g.locator('[aria-label="Ціна продажу"]').input_value(),'ширше',g.evaluate('document.documentElement.scrollWidth-innerWidth'))
    ok(not er,'js',er)
print('прайси: пройдено',N[0],'не пройдено',N[1])
