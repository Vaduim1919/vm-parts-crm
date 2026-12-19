exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import datetime as dt,glob,json,os,gzip,zipfile,threading
D='/home/claude/test/domains/vm/';sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
A=C('admin','test-pass-1');B2=C('admin','test-pass-1');S={s['code']:s['id'] for s in A.j('boot')['statuses'] if s['code']};ac=A.j('boot')['accounts'][0]['id']
# входи
L=A.j('sec')['logins'];ok(len(L)==2 and sum(int(x['me']) for x in L)==1,'два входи',L);o=[x for x in L if not int(x['me'])][0];A.j('sec.drop',id=o['id']);ok(B2('boot').status_code==401 and A('boot').status_code==200,'закрито один вхід')
A.j('users.save',name='Макс',login='max',**{'pass':'manager-1'},role='manager',perms=['settings','money'],active=1);M=C('max','manager-1');mid=[x for x in A.j('sec')['logins'] if x['user']=='Макс'][0]['id'];aid=[x for x in A.j('sec')['logins'] if int(x['me'])][0]['id']
M.j('sec.drop',id=aid);ok(A('boot').status_code==200 and len(M.j('sec')['logins'])==1,'чужий вхід працівник не закриє')
M2=C('max','manager-1');M2('logout');ok(M2('boot').status_code in(401,403) and M('boot').status_code==200,'вихід лише свій')
A.j('settings.save',idle_h='1');sql(f"update logins set seen_at=now()-interval 2 hour where id={mid}");ok(M('boot').status_code==401 and A('boot').status_code==200,'автовихід');A.j('settings.save',idle_h='0');M=C('max','manager-1')
u=sql("select id from users where login='max'");A.j('users.save',id=u,name='Макс',login='max',role='manager',perms=['settings','money'],active=0);ok(M('boot').status_code==401,'вимкнений працівник вилітає');A.j('users.save',id=u,name='Макс',login='max',role='manager',perms=['settings','money','delete'],active=1);M=C('max','manager-1')
# повторний запит
rid='abcdef0123456789';P=dict(rid=rid,client=dict(name='Іван Б',phone='0661230001'),items=[dict(name='Т',qty=1,price=100,cost=50)],ship='np',pay='cod');r=[]
T=[threading.Thread(target=lambda:r.append(requests.post(U+'api.php?a=orders.save',json=P,headers=dict(A.s.headers),cookies=A.s.cookies.get_dict()).json())) for _ in range(4)];[t.start() for t in T];[t.join() for t in T]
ok(len({x.get('id') for x in r})==1 and sql('select count(*) from orders')=='1','одне замовлення з чотирьох натискань',r);i=r[0]['id']
for _ in range(2): A.j('orders.pay',rid='pay-000000000001',id=i,amount=40,account_id=ac)
ok(float(A.j('orders.get',id=i)['paid'])==40,'оплата раз');A.j('orders.pay',id=i,amount=10,account_id=ac);A.j('orders.pay',id=i,amount=10,account_id=ac);ok(float(A.j('orders.get',id=i)['paid'])==60,'різні оплати проходять')
ok(M('orders.save',**{**P,'client':dict(name='Інший',phone='0661230009')}).json()['id']!=i,'позначка іншого користувача окрема')
# клієнт
b=A.j('contacts.before',phone='066 123 00 01');ok([x['id'] for x in b['open']]==[i] and b['refused']==0,'відкрите замовлення',b);A.j('orders.unpay',id=0) if 0 else None
j=A.j('orders.save',client=dict(name='Відмова',phone='0661230002'),items=[dict(name='Т',qty=1,price=1)],ship='np',pay='cod')['id'];A.j('orders.status',id=j,status_id=S['refused']);b=A.j('contacts.before',phone='0661230002');ok(b['refused']==1 and not b['open'],'відмови',b);ok(A.j('contacts.before',phone='0999999999')=={'open':[],'done':0,'refused':0},'новий клієнт')
# закритий період
old=(dt.date.today()-dt.timedelta(40)).isoformat();lock=(dt.date.today()-dt.timedelta(10)).isoformat();rec=A.j('purchase.receive',supplier_id=None,date=old,lines=[dict(name='Ф',sku='F1',qty=1,price=10)])['id'];A.j('money.save',type='out',amount=5,account_id=ac,category='Інше',created_at=old);m=A.j('money.list',q='')['rows'];mo=[x for x in m if float(x['amount'])==-5][0]['id']
ok(M('settings.save',lock_date=lock).status_code==200 and A.j('settings')['settings']['lock_date']=='','період закриває лише власник');ok(A('settings.save',lock_date=dt.date.today().isoformat()).status_code==422,'не сьогодні');A.j('settings.save',lock_date=lock)
for n,x in(('видалити',A('money.delete',id=mo)),('змінити',A('money.edit',id=mo,note='x')),('додати',A('money.save',type='out',amount=5,account_id=ac,category='Інше',created_at=old)),('прихід видалити',A('receipts.delete',id=rec)),('прихід змінити',A('receipts.edit',id=rec,note='x')),('прихід додати',A('purchase.receive',supplier_id=None,date=old,lines=[dict(name='Ф',sku='F1',qty=1,price=10)]))): ok(x.status_code==422 and 'закрито' in x.json()['error'],'закритий період: '+n,x.text)
ok(A('money.save',type='out',amount=5,account_id=ac,category='Інше').status_code==200,'сьогодні можна');A.j('settings.save',lock_date='');ok(A('money.delete',id=mo).status_code==200,'відкрито')
# копія в Telegram
ok(A('backup.send').status_code==422 and M('backup.send').status_code==422,'без пароля ні');ok(A('settings.save',bk_pass='short').status_code==422,'короткий');A.j('settings.save',tg_token='tok',tg_chat='77,88',bk_on='1',bk_pass='дуже-Довгий-1');ok('Довгий' not in sql("select v from settings where k='bk_pass'") and A.j('settings')['settings']['bk_pass']=='••••','пароль прихований')
M.j('settings.save',tg_chat='999',bk_on='0');ok(A.j('settings')['settings']['tg_chat']=='77,88','працівник не перенаправить копії');ok(A('backup.send').status_code==200,'надіслано')
z=R.get('http://127.0.0.1:8091/_file').content;open('/tmp/bk.zip','wb').write(z);ok(z[:2]==b'PK' and b'CREATE TABLE' not in z,'архів',z[:60]);import pyzipper
def ex(p):
    with pyzipper.AESZipFile('/tmp/bk.zip') as a: a.setpassword(p.encode());return a.read('crm.sql.gz')
ok(ex('дуже-Довгий-1')[:2]==b'\x1f\x8b','відкривається паролем');open('/tmp/bk.sql.gz','wb').write(ex('дуже-Довгий-1'));c=R.get('http://127.0.0.1:8091/_chat').json()['t'];ok('77' in c and '88' not in c.split('caption')[0],'лише перший чат',c[:300])
try: ex('bad-password');ok(False,'чужим паролем ні')
except RuntimeError: ok(True,'чужим паролем ні')
ok(not glob.glob(D+'vmparts_crm_data/tmp/*.zip'),'тимчасовий файл прибрано')
# копія справді відновлюється
subprocess.run("mariadb -e 'drop database if exists crm2;create database crm2'; zcat /tmp/bk.sql.gz | mariadb crm2",shell=True);q=lambda db,t:subprocess.run(['mariadb',db,'-Ne',f'select count(*) from {t}'],capture_output=True,text=True).stdout.strip()
ok(all(q('crm',t)==q('crm2',t) for t in('orders','order_items','contacts','products','stock_moves','receipts','users')) and int(q('crm2','money'))>=3,'відновлена база збігається');subprocess.run(['mariadb','-e','drop database crm2'])
print('захист: пройдено',N[0],'не пройдено',N[1])
