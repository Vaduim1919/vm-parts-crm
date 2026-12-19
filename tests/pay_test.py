exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import re,threading,json
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
run=lambda c:subprocess.run(c,shell=True,capture_output=True,text=True).stdout
cron=lambda:(sql("delete from settings where k like 'job%' or k like 'cron%'"),run('cd /home/claude/test/domains/vm/public_html/crm && php cron.php'))
run('openssl genrsa -out /tmp/nv.pem 2048 2>/dev/null; openssl rsa -in /tmp/nv.pem -pubout -out /tmp/nv.pub 2>/dev/null')
A=C('admin','test-pass-1');log=lambda t:[l[1] for l in R.get(M+'_log').json() if l[0]==t]
nv=lambda:R.get(M+'_nv').json();cb=lambda:R.get(M+'_cb').json()
acc=A.j('boot')['accounts'];bank=acc[-1]['id']
ok(A('settings.save',nv_key='abc').status_code==422,'поганий ключ ні')
A.j('settings.save',nv_on='1',nv_id='2',nv_key=open('/tmp/nv.pem').read(),nv_mode='prod',nv_acc=str(bank),nv_fee='1.3')
ok('PRIVATE' not in sql("select v from settings where k='nv_key'"),'ключ зашифровано');g=A.j('settings');ok('••' in json.dumps(g,ensure_ascii=False) and 'PRIVATE' not in json.dumps(g),'ключ не віддається')
ok(A.j('pay.test')['ok'],'перевірка ключа')
A.j('purchase.receive',supplier_id=None,lines=[dict(name='Чохол',sku='CH-1',qty=50,price=100,sale=200)]);p=A.j('products.suggest',q='CH-1')[0]['id']
def mk(pay='fop',qty=2,disc=0,ph='0661110001'): return A.j('orders.save',client=dict(name='Іван Бондар',phone=ph),items=[dict(product_id=p,name='Чохол "X"',sku='CH-1',qty=qty,price=200,cost=100)],ship='pickup',pay=pay,discount=disc)['id']
G=lambda i:A.j('orders.get',id=i)
def go(k): r=requests.get(U+'pay.php?k='+k,allow_redirects=False);return r.headers.get('Location','')
page=lambda k,x='':requests.get(U+'p.php?k='+k+x)
def paid(sid,st='paid',post=True):
    R.post(M+'_nv',json=dict(id=sid,status=st))
    if post: return requests.post(U+'pay.php',json=dict(id=sid,status=st,amount=999999)).status_code
# повна оплата
a=mk();k=A.j('pay.link',id=a)['k'];ok('Оплатити 400,00' in page(k).text,'кнопка');u=go(k);sid=u.split('/')[-1];ok('payhere' in u,'перехід',u)
s=log('NV /session')[-1];ok(s['client_phone']=='+380661110001' and s['client_last_name']=='Бондар' and s['callback_url'].endswith('/pay.php') and '\\' not in s['callback_url'],'сесія',s);q=log('NV /payment')[-1];ok(q['amount']==400 and q['products'][0]['count']==2,'платіж',q)
ok(go(k)==u,'та сама сесія');ok(requests.post(U+'pay.php',json=dict(id=sid,status='paid')).status_code==200 and float(G(a)['paid'])==0,'підробка не зарахована')
ok(requests.post(U+'pay.php',json=dict(id='nope-nope-nope')).status_code==404,'чужа сесія')
T=[threading.Thread(target=paid,args=(sid,)) for _ in range(6)];[t.start() for t in T];[t.join() for t in T]
o=G(a);ok(float(o['paid'])==400 and len([x for x in o['pays'] if x['kind']=='order'])==1,'раз, хоч 6 сповіщень',o['pays']);ok(o['pays'][0]['account']==acc[-1]['name'],'каса');ok(sql("select amount from money where category='Комісія NovaPay'")=='-5.20','комісія')
t=page(k,'&paid=1').text;ok('отримано' in t and 'Оплатити' not in t,'подяка');ok('paid=e' in go(k),'двічі не платить');ok(A('pay.link',id=a).status_code==422,'оплачене')
# передоплата, зміна суми, невдала спроба, без сповіщення
b=mk('cod');k=A.j('orders.link',id=b)['k'];ok('Оплатити' not in page(k).text,'накладений без кнопки');A.j('pay.link',id=b,sum=150);t=page(k).text;ok('Оплатити 150,00' in t and '250,00' in t,'передоплата')
u1=go(k);A.j('pay.link',id=b,sum=100);u2=go(k);s1,s2=u1.split('/')[-1],u2.split('/')[-1];ok(s1!=s2 and nv()[s1]['status']=='expired','стара закрита')
paid(s2,'failed');ok('не пройшла' in page(k).text,'невдала');u3=go(k);s3=u3.split('/')[-1];ok(s3!=s2 and nv()[s2]['status']=='expired','нова після невдалої')
ok(A('pay.link',id=b,sum=500).status_code==422,'забагато');paid(s3,post=False);cron();ok(float(G(b)['paid'])==100,'крон зарахував');ok('Оплатити' not in page(k).text,'решта накладеним')
sql(f"update orders set ttn='20450000000001' where id={b}");ok(A('pay.link',id=b).status_code==422,'після ТТН не можна')
# повернення
r=A.j('pay.refund',id=G(a)['nv'][0]['id']);ok(r['status']=='voided' and float(G(a)['paid'])==0,'повернення');ok(A('pay.refund',id=G(a)['nv'][0]['id']).status_code==422,'двічі ні')
ok(A('orders.delete',id=b).status_code==422,'не видаляється')
A.j('settings.save',nv_mode='test');d=mk(ph='0661110009');k=A.j('orders.link',id=d)['k'];ok('Оплатити' not in page(k).text,'тест не показує клієнтам');A.j('settings.save',nv_mode='prod');ok('Оплатити' in page(k).text,'робочий')
# чеки
ok(A('fiscal.issue',id=d,sum=1,how='card').status_code==422,'без Checkbox');A.j('settings.save',cb_on='1',cb_key='lic',cb_pin='9');ok('PIN' in A('fiscal.test').json()['error'],'поганий PIN');A.j('settings.save',cb_pin='1234');ok(A.j('fiscal.test')=={'reg':'TEST777','test':True,'open':False},'каса')
c=mk(disc=50);A.j('orders.pay',id=c,amount=350,account_id=bank);A.j('fiscal.issue',id=c,sum=350,how='card');f=G(c)['fis'];ok(len(f)==1 and f[0]['status']=='DONE' and f[0]['kind']=='sell' and f[0]['fcode'],'чек',f)
q=log('POST /receipts/sell')[-1];ok(q['goods'][0]['quantity']==2000 and q['goods'][0]['good']['price']==20000 and q['discounts'][0]['value']==5000 and q['payments'][0]=={'type':'CASHLESS','value':35000,'label':'Картка'},'тіло',q)
ok(A('fiscal.issue',id=c,sum=1,how='card').status_code==422,'другий ні');ok(A.s.get(U+f"api.php?a=check&id={f[0]['id']}").content[:4]==b'%PDF','pdf')
k=A.j('orders.link',id=c)['k'];ok('Чек на 350,00' in page(k).text,'клієнту');ok(requests.get(U+f"pay.php?k={k}&c={f[0]['id']}").content[:4]==b'%PDF','pdf клієнту');ok(requests.get(U+f"pay.php?k={A.j('orders.link',id=d)['k']}&c={f[0]['id']}").status_code==404,'чужий чек ні');ok(requests.get(U+f"api.php?a=check&id={f[0]['id']}").status_code==401,'без входу ні')
# ланцюжок: онлайн-передоплата сама + післяплата
e=mk('cod');k=A.j('pay.link',id=e,sum=100)['k'];paid(go(k).split('/')[-1]);f=G(e)['fis'];ok(len(f)==1 and f[0]['kind']=='pre' and f[0]['status']=='DONE','авточек передплати',f);q=log('POST /prepayment-receipts')[-1];ok(q['payments'][0]['label']=='Платіж через інтегратора NovaPay' and q['payments'][0]['value']==10000,'назва',q)
A.j('orders.pay',id=e,amount=300,account_id=bank);A.j('fiscal.issue',id=e,sum=300,how='cod');f=G(e)['fis'];ok([x['kind'] for x in f]==['pre','post'] and float(G(e)['fis_left'])==0,'післяплата',f)
ok(A('fiscal.back',id=e).status_code==422,'лише разом');A.j('fiscal.back',id=e,full=1);x=G(e);ok(float(x['fis_left'])==400 and x['fis'][-1]['kind']=='ret' and float(x['fis'][-1]['amount'])==400,'ланцюжок повернено',x['fis'])
# часткове повернення, потім решта
h=mk(qty=3);A.j('orders.pay',id=h,amount=600,account_id=bank);A.j('fiscal.issue',id=h,sum=600,how='cash');ok(A('fiscal.back',id=h).status_code==422,'нема що')
it=G(h)['items'][0]['id'];A.j('orders.status',id=h,status_id=int(sql("select id from statuses where code='sent'")));A.j('orders.return',id=h,rets={str(it):1},bad=0,reason='',refund=200,account_id=bank);A.j('fiscal.back',id=h);q=log('POST /receipts/sell')[-1];ok(q['goods'][0]['is_return'] and q['goods'][0]['quantity']==1000 and q['payments'][0]=={'type':'CASH','value':20000,'label':'Готівка'} and q['related_receipt_id'],'часткове',q);ok(A('fiscal.back',id=h).status_code==422,'те саме двічі ні');A.j('fiscal.back',id=h,full=1);ok(log('POST /receipts/sell')[-1]['goods'][0]['quantity']==2000,'решта')
# загублена відповідь: чек один
w=mk();A.j('orders.pay',id=w,amount=400,account_id=bank);R.post(M+'_cb',json=dict(mode='lost'));n=cb()['n'];ok('черзі' in A('fiscal.issue',id=w,sum=400,how='card').json()['error'],'черга');ok(G(w)['fis'][0]['status']=='wait','чекає');cron();ok(G(w)['fis'][0]['status']=='DONE' and cb()['n']==n+1,'без дубля',G(w)['fis'])
# відмова: вручну без сліду, авто лишає запис, гроші записані
y=mk();R.post(M+'_cb',json=dict(mode='bad'));A.j('orders.pay',id=y,amount=400,account_id=bank);ok('заблоковано' in A('fiscal.issue',id=y,sum=400,how='card').json()['error'] and G(y)['fis']==[],'відмова')
z=mk(ph='0661110077');k=A.j('pay.link',id=z)['k'];paid(go(k).split('/')[-1]);x=G(z);ok(float(x['paid'])==400 and x['fis'][0]['status']=='ERROR','гроші є, чек ні',x['fis']);R.post(M+'_cb',json=dict(mode=''));A.j('fiscal.retry',id=x['fis'][0]['id']);ok(G(z)['fis'][-1]['status']=='DONE','повтор')
A.j('pay.refund',id=G(z)['nv'][0]['id']);ok(G(z)['fis'][-1]['kind']=='ret' and G(z)['fis'][-1]['status']=='DONE','повернення з чеком',G(z)['fis'])
# стара зміна й одночасні натискання
R.post(M+'_cb',json=dict(old=1));old=cb()['shift']['id'];v=mk();A.j('orders.pay',id=v,amount=400,account_id=bank);rs=[];T=[threading.Thread(target=lambda:rs.append(C('admin','test-pass-1')('fiscal.issue',id=v,sum=400,how='card').status_code)) for _ in range(4)];[t.start() for t in T];[t.join() for t in T];ok(sorted(rs)==[200,422,422,422] and len(G(v)['fis'])==1,'4 натискання, 1 чек',rs);ok(cb()['shift']['id']!=old,'стара зміна закрита');A.j('fiscal.close');ok(cb()['shift']['status']=='CLOSED','закрито')
# ролі
A.j('users.save',login='mgr',name='М',pass_='x',**{'pass':'Kvitka-Sonce-8841'},role='manager',perms=['settings'],active=1);m=C('mgr','Kvitka-Sonce-8841');m('settings.save',cb_pin='0',nv_id='7');ok(sql("select count(*) from sec_log")!='' and A.j('pay.test')['ok'] and A.j('fiscal.test')['reg']=='TEST777','працівник ключі не змінить')
print('оплата: пройдено',N[0],'не пройдено',N[1])
