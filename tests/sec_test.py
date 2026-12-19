exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import hmac,hashlib,base64,time,struct,glob,gzip,re
D='/home/claude/test/domains/vm/';sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
def otp(s,k=0):
    s=s.replace(' ','');h=hmac.new(base64.b32decode(s),struct.pack('>Q',int(time.time())//30+k),hashlib.sha1).digest();i=h[19]&15;return '%06d'%((struct.unpack('>I',h[i:i+4])[0]&0x7fffffff)%10**6)
A=C('admin','test-pass-1');ok(A.ok,'login')
# ключі в базі та копіях
A.j('settings.save',np_key='npkey-SECRET1',tg_token='tgtok-SECRET2',tg_chat='1',prom=[dict(name='VM',token='prom-SECRET3',on=1)])
raw=sql("select v from settings where k in('np_key','tg_token','prom')");ok('SECRET' not in raw and raw.count('$enc')==3,'ключі зашифровано',raw[:80])
s=A.j('settings')['settings'];ok(s['np_key']=='••••RET1' and s['prom'][0]['token']=='••••RET3','читаються')
A.j('settings.save',prom=s['prom'],np_key=s['np_key']);ok(A.j('settings')['settings']['prom'][0]['token']=='••••RET3','маска не псує ключ')
b=A.j('backup.make')['name'];ok(re.fullmatch(r'crm-[\d-]+-[0-9a-f]{12}\.sql\.gz',b),'назва копії не вгадується',b);f=glob.glob(D+'vmparts_crm_data/backups/'+b)[0];ok('SECRET' not in gzip.open(f,'rt').read(),'копія без ключів');ok(oct(os.stat(f).st_mode)[-3:]=='600','права копії')
r=A.s.get(U+'api.php',params=dict(a='backup.get',name=b));ok(r.status_code==200 and len(r.content)>500,'копія завантажується');ok(A.s.get(U+'api.php',params=dict(a='backup.get',name='../config.php')).status_code==422,'чужий шлях')
kf=D+'vmparts_crm_data/secret.key';ok(oct(os.stat(kf).st_mode)[-3:]=='600','права ключа')
# права
A.j('users.save',name='Макс',login='max',**{'pass':'manager-1'},role='manager',perms=['settings'],active=1);M=C('max','manager-1')
ok(M('users.save',name='x',login='zz',**{'pass':'long-pass-9'},role='manager',perms=['money'],active=1).status_code==422,'працівник не роздає права')
ok(M.j('settings')['users']==[],'не бачить працівників');M.j('settings.save',gh_repo='evil/repo',company='X');ok(sql("select v from settings where k='gh_repo'")=='' ,'джерело оновлень змінює власник')
ok(M.s.get(U+'api.php',params=dict(a='export',kind='contacts')).status_code==422 and A.s.get(U+'api.php',params=dict(a='export',kind='contacts')).status_code==200,'вивантаження лише з правом')
ok(M('update.apply').status_code==422 and M.s.get(U+'api.php',params=dict(a='backup.get',name=b)).status_code==422,'оновлення та копії')
ok(all(A('users.save',name='x',login='petro',**{'pass':p},role='manager',perms=[],active=1).status_code==422 for p in('12345678','password1','aaaaaaaa','petro-2026','короткий'[:5])),'слабкі паролі')
# файли
c=A.j('orders.save',client=dict(name='Т',phone='0501112233'),items=[dict(name='Т',qty=1,price=100,cost=50)],ship='pickup',pay='cash')['id']
png=open('/home/claude/crm/assets/icon-192.png','rb').read();u=lambda X,n,b:X.s.post(U+'api.php?a=files.upload',data=dict(id=c),files=dict(file=(n,b)))
ok(u(A,'a.png',png).status_code==200 and u(A,'x.php.png',b'<?php echo 1;').status_code==422 and u(A,'x.svg',b'<svg onload=alert(1)></svg>').status_code==422,'лише фото і PDF')
fid=A.j('orders.get',id=c)['files'][0]['id'];ok(M('files.delete',id=fid).status_code==422,'чужий файл не видалити');A.j('files.delete',id=fid)
# гроші
a0=A.j('boot')['accounts'][0]['id'];A.j('orders.pay',id=c,amount=40,account_id=a0);ok(A('orders.pay',id=c,amount=-41,account_id=a0).status_code==422 and A('orders.pay',id=c,amount=-40,account_id=a0).status_code==200,'повернення не більше оплати')
# заголовки
h=R.get(U+'index.php').headers;ok("script-src 'self'" in h['Content-Security-Policy'] and "object-src 'none'" in h['Content-Security-Policy'] and h['X-Content-Type-Options']=='nosniff' and 'Permissions-Policy' in h,'заголовки')
h=R.post(U+'api.php?a=boot',json={},headers={'X-CRM':'1','X-Forwarded-Proto':'https'});ok('max-age' in h.headers.get('Strict-Transport-Security','') and 'secure' in h.headers['Set-Cookie'].lower() and 'httponly' in h.headers['Set-Cookie'].lower(),'https')
for p in('app/config.php','app/secure.php','storage/.htaccess','app/.htaccess','install.php','.htaccess'): ok(R.get(U+p).status_code in(403,404),'закрито '+p)
# код із телефона
ok(A('sec.begin',**{'pass':'bad'}).status_code==422,'пароль перед увімкненням');g=A.j('sec.begin',**{'pass':'test-pass-1'});k=g['secret'];ok('otpauth://totp/' in g['uri'] and len(k.replace(' ',''))==32,'секрет')
ok(A('sec.enable',tmp=g['tmp'],code='000000').status_code==422 and M('sec.enable',tmp=g['tmp'],code=otp(k)).status_code==422,'чужий або невірний код')
rc=A.j('sec.enable',tmp=g['tmp'],code=otp(k))['codes'];ok(len(rc)==8,'запасні коди');ok(k.replace(' ','') not in sql('select totp from users where id=1'),'секрет зашифровано')
L=lambda x=None,**d:(x or requests.Session()).post(U+'api.php?a=login',json=dict(login='admin',**{'pass':'test-pass-1'},**d),headers={'X-CRM':'1'})
r=L();ok(r.json()=={'need':'code'},'потрібен код',r.text);ok(L(code=otp(k)).status_code==422,'той самий код удруге не діє');ok(L(code='123').status_code==422,'невірний')
ok('csrf' in L(code=otp(k,1)).json(),'наступний код');ok('csrf' in L(code=rc[0].upper()).json() and L(code=rc[0]).status_code==422,'запасний лише раз')
ok(A.j('sec')['codes']==7 and A.j('sec')['totp'],'стан')
# інші пристрої
x=requests.Session();r=L(x,code=rc[1]);x.headers['X-CRM']=r.json()['csrf'];ok(x.post(U+'api.php?a=boot',json={}).status_code==200,'другий пристрій');A.j('sec.others');ok(x.post(U+'api.php?a=boot',json={}).status_code==401 and A('boot').status_code==200,'закрито інші входи')
# порятунок через хостинг
p=D+'vmparts_crm_data/reset-2fa.txt';open(p,'w').write('admin\n');os.chmod(p,0o666);ok('csrf' in L().json() and not os.path.exists(p),'файл на хостингу');ok('csrf' in L().json(),'2FA вимкнено')
# перебір: чужий закривається, знайомий пристрій входить
sql('delete from login_fails');z=[requests.Session().post(U+'api.php?a=login',json=dict(login='admin',**{'pass':'no%d'%i}),headers={'X-CRM':'1'}).json().get('error','') for i in range(12)];ok('Забагато' in z[-1] and 'Забагато' not in z[8],'перебір спинено',z[-3:])
ok('Забагато' in L().json().get('error',''),'новий пристрій чекає');ok('csrf' in L(A.s).json(),'знайомий пристрій входить');A.s.headers['X-CRM']=L(A.s).json()['csrf'];sql('delete from login_fails')
# журнал
A.j('orders.delete',id=A.j('orders.save',client=dict(name='В',phone='0501112299'),items=[dict(name='Т',qty=1,price=1,cost=1)],ship='pickup',pay='cash')['id'])
q=A.j('sec');t=' | '.join(l['text'] for l in q['log']['rows']);ok(all(w in t for w in('Видалено замовлення: №','Вивантажено таблицю: клієнти','Завантажено копію бази','Змінено налаштування: Нова Пошта, Telegram, Prom','Невірний пароль для «admin»','Увімкнено код','нового пристрою')),'журнал',t[:900]);ok('SECRET' not in t and 'test-pass' not in t,'без секретів')
ok(len(q['checks'])==8 and 'checks' not in M.j('sec') and all(l['user']=='Макс' for l in M.j('sec')['log']['rows']),'перевірки лише власнику')
# відкат знімає шифр, нічні завдання повертають
php=lambda c:subprocess.run(['php','-r',f"require '{D}public_html/crm/app/boot.php';"+c],capture_output=True,text=True).stdout
php('Set::unseal();');ok('npkey-SECRET1' in sql("select v from settings where k='np_key'"),'відкат: звичайний вигляд');ok(php('echo count(Set::bare());Set::sealAll();echo count(Set::bare()),Set::get("np_key");')=='30npkey-SECRET1','знову зашифровано')
# етикетки
A.j('purchase.receive',supplier_id=None,lines=[dict(name='Фільтр <b>"О\'й"</b>',sku='WL-1',qty=3,price=10,sale=20)]);pid=A.j('products.suggest',q='WL-1')[0]['id'];rid=sql('select max(id) from receipts')
v=A.s.get(U+'print.php',params=dict(t='labels',p=f'{pid}:2',price=1)).text;ok(v.count('class="l"')==2 and '29%08d'%pid in v and '<b>"О' not in v and '20 ₴' in v,'етикетки');ok(A.s.get(U+'print.php',params=dict(t='labels',r=rid,z='40x25')).text.count('class="l"')==3,'на прихід')
ok(A.j('products.suggest',q='29%08d'%pid)[0]['id']==pid,'пошук за етикеткою');n=A.j('counts.start')['id'];ok(A.j('counts.scan',id=n,q='29%08d'%pid)['fact']==1,'переоблік за етикеткою');ok('class="l"' not in requests.get(U+'print.php?t=labels&p=1').text,'без входу')
print('безпека: пройдено',N[0],'не пройдено',N[1])
