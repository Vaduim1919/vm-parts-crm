# Атака на власну тестову копію: усі дії API без входу, без позначки, з малими правами, з ін'єкціями; публічні сторінки; XSS.
exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import re,time,subprocess,json
src=open('/home/claude/crm/api.php').read();ACT=sorted(set(re.findall(r"'([a-z]+(?:\.[a-zA-Z]+)?)' => (?:fn|function|\$P)",src)));ACT=[a for a in ACT if a not in('logout',)]
print('дій API:',len(ACT))
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
S=lambda:sql("select (select count(*) from orders),(select count(*) from contacts),(select count(*) from money),(select sum(amount) from money),(select count(*) from products),(select count(*) from users),(select md5(group_concat(k,v order by k)) from settings where k not like 'job%')")
A=C('admin','test-pass-1')
# 1. без входу
b0=S();bad=[a for a in ACT if a!='login' for m in('post','get') if (lambda r:r.status_code!=401)(getattr(requests,m)(U+'api.php?a='+a,**({'json':{'id':1}} if m=='post' else {})))];ok(not bad,'без входу',bad)
# 2. CSRF: сесія є, позначки немає
ck=A.s.cookies.get_dict();bad=[]
BIN=['export','file','label','registry','backup.get','check']
for a in ACT:
    if a in BIN+['boot','login']: continue
    for h in({},{'X-CRM':'1'},{'X-CRM':'a'*32}):
        r=requests.post(U+'api.php?a='+a,json={'id':1},cookies=ck,headers=h)
        if r.status_code!=403: bad.append((a,r.status_code))
    r=requests.get(U+'api.php?a='+a+'&id=1',cookies=ck)
    if r.status_code!=405: bad.append((a,'get',r.status_code))
ok(not bad,'CSRF',bad[:5]);ok(S()==b0,'дані не змінились після 1 і 2')
# 3. працівник без жодного права
A.j('users.save',login='zero',name='Нуль',role='manager',perms=[],active=1,**{'pass':'Veselka-Dub-7719'});Z=C('zero','Veselka-Dub-7719')
deny=[a for a in ACT if re.match(r'(users|backup|update|settings\.save|money|reports|logo|sec|import|ro|fiscal\.(close|drop|back)|pay\.(refund|test)|export)',a)]
ok(Z('boot').status_code==200,'працівник увійшов');h0=S()
deny+=[a for a in ACT if re.match(r'(receipts|counts|prices\.(list|save|url|refresh|drop)|purchase\.receive|ret|stock|staff|pay\.)',a)]
full=dict(id=1,type='out',amount=5,account_id=1,qty=1,lines=[dict(name='x',qty=1,price=1)],name='x',status_id=1,staff_id=1,month='2026-12',supplier_id=1,items=[],ids=[1])
op=[]
for a in sorted(set(deny)):
    for b in({'id':1},full):
        r=Z(a,**b)
        if r.status_code==200: op.append((a,r.text[:90]))
print('відкрите працівнику без прав:',op)
wr=[a for a in ACT if re.search(r'delete|unpay|merge|drop|writeoff|bulk|supplier',a)];op2=[]
for a in wr:
    r=Z(a,**full)
    if r.status_code==200: op2.append((a,r.text[:60]))
print('видалення й подібне без прав:',op2);print('змінилось:',h0!=S())
t=json.dumps([Z(a,id=1,q='').json() if Z(a,id=1,q='').headers.get('content-type','').startswith('application/json') else 0 for a in('boot','orders.list','orders.get','contacts.list','products.list','settings')],ensure_ascii=False);ok('"cost"' not in t or not re.search(r'"cost": ?[1-9]',t),'закупка видна без права');ok('profit' not in t or not re.search(r'"profit": ?-?[1-9]',t),'прибуток видно без права')
# 4. SQL-ін'єкції в кожне поле кожної дії читання й запису
KEYS='id q sort dir page status source manager from to supplier bal category name phone text note order_id contact_id product_id account_id sum amount sku ttn k kind type group by period user city flag orders created_from created_to reason perms date lines items client ids f'.split()
P=["'","1' OR '1'='1","1) UNION SELECT login,pass,3 FROM users-- -","1;SELECT SLEEP(3)-- -","1' AND SLEEP(3)-- -","id,(SELECT SLEEP(3))","\\","%00","{$x}","../../../../etc/passwd"]
skip=re.compile(r'(update|backup|import|ro\.|np\.|prom|tg|users\.|me\.|sec|fiscal|pay\.|settings\.save|logo|files\.upload|delete|merge)')
slow=[];err=[];leak=[];n=0
L=[a for a in ACT if not skip.search(a) and a not in('login','boot')]
for a in L:
    for p in P:
        for body in({k:p for k in KEYS},{k:[p,{p:p}] for k in KEYS},{'id':1,'sort':p,'dir':p,'q':p}):
            t0=time.time();r=A(a,**body);n+=1;dt=time.time()-t0
            if dt>2.5: slow.append((a,p,dt))
            if r.status_code>=500: err.append((a,p[:20],type(body['id']).__name__,r.text[:80]))
            if re.search(r'SQLSTATE|syntax to use|\$2y\$|root:x:|Stack trace|/home/claude',r.text): leak.append((a,p,r.text[:120]))
print('запитів з ін’єкціями:',n,'дій:',len(L));ok(not slow,'SQL: затримка спрацювала',slow[:3]);ok(not leak,'витік тексту помилок',leak[:3]);ok(not err,'збій 500');print('відповідь 500:',len(err),sorted(set(x[0]+'/'+x[2] for x in err))[:40])
ok(sql('select count(*) from users')=='%d'%(int(b0.split('\t')[5])+1),'користувачі цілі')
# 5. публічні адреси
bad=[]
for u in['p.php','pay.php','print.php','cron.php','install.php','index.php']:
    for q in["?k='","?k[]=1","?k="+"a"*32,"?k="+"a"*32+"&c=1' OR 1","?k=../../app/config.php","?id=1","?id=1 OR 1=1","?key=x","?t=<script>alert(1)</script>"]:
        for r in(requests.get(U+u+q,allow_redirects=False),requests.post(U+u+q,data='{"id":["x"],"status":{}}',allow_redirects=False)):
            if r.status_code==500 or re.search(r'SQLSTATE|Fatal|Warning|<script>alert|\$2y\$',r.text): bad.append((u,q,r.status_code,r.text[:80]))
ok(not bad,'публічні',bad[:4])
for f in['app/config.php','app/core.php','app/install-code.php','storage/','storage/secret.key','app/','.git/config','assets/../app/config.php','assets/%2e%2e/app/config.php','error.log','composer.json','.env','backup.sql','storage/backups/']:
    r=requests.get(U+f);ok(r.status_code in(403,404) ,'відкрито '+f,r.status_code)
# 6. підміна адреси, методи, заголовки
r=requests.get(U,headers={'Host':'evil.example'});ok('evil.example' not in r.text,'Host у сторінці');r=requests.get(U);c=requests.post(U+'api.php?a=login',json={'login':'admin','pass':'test-pass-1'},headers={'X-CRM':'1'}).headers.get('Set-Cookie','').lower();ok('httponly' in c and 'samesite' in c,'cookie',c);ok("script-src 'self'" in r.headers.get('Content-Security-Policy','') and 'unsafe-inline' not in re.search(r'script-src[^;]*',r.headers['Content-Security-Policy']).group(),'CSP');ok('PHP/' not in str(r.headers),'версія PHP видна',r.headers.get('X-Powered-By'))
r=requests.get(U,cookies={list(ck)[0]:'a'*32});ok('a'*32 not in r.headers.get('Set-Cookie',''),'фіксація сесії')
ok(requests.post(U+'api.php?a=login',json={'login':['x'],'pass':{'a':1}},headers={'X-CRM':'1'}).status_code in(401,422),'вхід масивом');ok(requests.post(U+'api.php?a=login',json={'login':"admin' -- -",'pass':'x'},headers={'X-CRM':'1'}).status_code in(401,422),'вхід ін’єкцією')
# 7. XSS: отруєні дані в усіх полях, відкриваємо всі сторінки
X='<img src=x onerror=window.PWN=1><script>window.PWN=1</script>"\'><svg onload=window.PWN=1>'
i=A.j('orders.save',client=dict(name=X,phone='0660001122'),items=[dict(name=X,sku='X1',qty=1,price=10,cost=5)],ship='np',ship_city=X[:100],ship_wh=X[:100],pay='fop',note=X,car=X[:100],source='OLX')['id'];A.j('orders.comment',id=i,text=X);A.j('orders.msg',id=i,x=X,c='Viber');A.j('leads.save',name=X,phone='0660001123',text=X,status='new');A.j('tasks.save',text=X,due_at='',user_id='',order_id=i)
k=A.j('orders.link',id=i)['k'];cid=A.j('orders.get',id=i)['client_id']
from playwright.sync_api import sync_playwright as PW
with PW() as p:
    g=p.chromium.launch().new_page();g.goto(U);g.fill('#login','admin');g.fill('#pass','test-pass-1');g.click('button.p');g.wait_for_selector('.k');h=[]
    for u in['#orders','#list','#ship','#buy','#stock','#clients','#tasks','#leads','#money','#reports','#settings',f'#o{i}',f'#c{cid}',f'p.php?k={k}',f'print.php?id={i}']:
        g.goto(U+u);g.wait_for_timeout(900)
        if g.evaluate('!!window.PWN') or g.locator('img[src=x]').count(): h.append(u)
    ok(not h,'XSS',h)
print('атака: пройдено',N[0],'не пройдено',N[1])
