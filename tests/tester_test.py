# Знахідки тестувальника: кожна перевірка без виправлення падає
exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import threading,subprocess
def sql(q):
    r=subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True)
    if r.returncode: raise SystemExit('SQL: '+r.stderr[:300])
    return [l.split('\t') for l in r.stdout.strip().split('\n') if l]
A=C('admin','test-pass-1');B=A.j('boot');S={s['code']:s['id'] for s in B['statuses']};AC=B['accounts'][0]['id'];AC2=B['accounts'][1]['id']
cl=dict(name='Тест Клієнт',phone='0660000001')
qty=lambda p:float(sql(f'select qty from products where id={p}')[0][0])
def prod(n,q=10):
    p=A.j('products.save',name=n,sku=n,price=100,cost=50)['id'];A.j('purchase.receive',lines=[dict(product_id=p,name=n,qty=q,price=50)]);return p
def order(p,q=2,st='done'):
    i=A.j('orders.save',client=cl,items=[dict(product_id=p,name='x',qty=q,price=100,cost=50)],ship='pickup',pay='cash')['id'];A.j('orders.pay',id=i,amount=100*q,account_id=AC);A.j('orders.status',id=i,status_id=S[st]);return i
# 1 скасування бракованого повернення
p=prod('TS-1');o=order(p);it=A.j('orders.get',id=o)['items'][0]['id'];ok(qty(p)==8,'продано');A.j('orders.return',id=o,rets={it:2},bad=1,reason='Брак');ok(qty(p)==8,'брак не на складі',qty(p))
A.j('orders.return',id=o,rets={it:0});ok(qty(p)==8,'скасований брак повертає склад',qty(p))
A.j('orders.return',id=o,rets={it:1},bad=1);A.j('orders.return',id=o,rets={it:2},bad=0);ok(qty(p)==9,'один брак, один цілий',qty(p));A.j('orders.return',id=o,rets={it:1});ok(qty(p) in(8,9),'скасували один',qty(p));A.j('orders.return',id=o,rets={it:0});ok(qty(p)==8,'скасували обидва',qty(p))
f=sql(f'select coalesce(sum(if(bad=1,qty*cost,0)),0),sum(qty) from returns where order_id={o}')[0];ok(float(f[0])==0 and float(f[1])==0,'збиток від браку знято',f)
# 2 той самий товар двома рядками в поверненні постачальнику
p=A.j('products.save',name='TS-2',sku='TS-2',price=9,cost=5)['id'];A.j('purchase.receive',lines=[dict(product_id=p,name='x',qty=10,price=5)]);r=A.j('purchase.receive',lines=[dict(product_id=p,name='x',qty=1,price=5),dict(product_id=p,name='x',qty=1,price=5)])['id'];L=[i['id'] for i in A.j('receipts.get',id=r)['items']]
A.j('receipts.return',id=r,lines={L[0]:1});x=A('receipts.return',id=r,lines={L[0]:1,L[1]:1});ok(x.status_code==422,'повернули більше, ніж у приході',x.text[:100])
p=prod('TS-2b',2);r=sql(f'select receipt_id,id from receipt_items where product_id={p}')[0];x=A('receipts.return',id=int(r[0]),lines={r[1]:1},refund=500,account_id=AC);ok(x.status_code==422,'постачальник повернув більше суми',x.text[:100])
# 3 дати
for a,d in [('money.save',dict(type='in',amount=5,account_id=AC,created_at='2099-01-01')),('money.save',dict(type='in',amount=5,account_id=AC,created_at='2026-02-31')),('purchase.receive',dict(lines=[dict(name='d',qty=1,price=1)],date='2026-02-31'))]:
    x=A(a,**d);ok(x.status_code==422,'дата '+a+' '+str(d.get('created_at',d.get('date'))),(x.status_code,x.text[:100]))
for a in ['orders.list','money.list','receipts.list','contacts.list','reports','reports.flow','reports.returns','reports.stock']:
    x=A(a,**{'from':'2026-02-31','to':'абв','a_from':'2026-99-99','a_to':'x','created_from':'2026-02-31'});ok(x.status_code in(200,422),'фільтр дат '+a,(x.status_code,x.text[:100]))
x=A('tasks.save',text='т',due_at='2026-02-31');ok(x.status_code in(200,422),'справа з датою',(x.status_code,x.text[:100]))
# 4 подвійне натискання
def twice(a,**d):
    R_=[];T=[threading.Thread(target=lambda:R_.append(A(a,rid='rid-'+a.replace('.','-')+'-001',**d).status_code)) for _ in range(2)];[t.start() for t in T];[t.join() for t in T];return R_
p=prod('TS-4');me=sql("select id from users limit 1")[0][0]
twice('payroll.pay',staff_id=int(me),amount=100,month='2026-12',account_id=AC);ok(sql("select count(*) from money where category='Зарплата'")[0][0]=='1','зарплата двічі',sql("select count(*) from money where category='Зарплата'"))
twice('products.writeoff',id=p,qty=1,note='x');ok(qty(p)==9,'списання двічі',qty(p))
r=sql(f'select receipt_id,id from receipt_items where product_id={p}')[0];twice('receipts.return',id=int(r[0]),lines={r[1]:1});ok(qty(p)==8,'повернення постачальнику двічі',qty(p))
c=A.j('contacts.save',name='Пост Дубль',is_supplier=1)['id']
# 5 видалення замовлення одночасно зі зміною статусу
bad=0
for k in range(25):
    q0=qty(p);i=A.j('orders.save',client=cl,items=[dict(product_id=p,name='x',qty=1,price=10)],ship='pickup',pay='cash')['id']
    T=[threading.Thread(target=lambda:A('orders.status',id=i,status_id=S['sent'])),threading.Thread(target=lambda:A('orders.delete',id=i))];[t.start() for t in T];[t.join() for t in T]
    if not sql(f'select id from orders where id={i}') and qty(p)!=q0: bad+=1
    if sql(f'select id from orders where id={i}'): A.j('orders.delete',id=i)
ok(bad==0,'видалення під час відправлення губить товар',bad)
# 5а прихід видаляють двічі водночас; оплату, з якої вже повернули
def par(*f):
    T=[threading.Thread(target=x) for x in f];[t.start() for t in T];[t.join() for t in T]
p=prod('TS-5',100);bad=0
for k in range(12):
    r=A.j('purchase.receive',lines=[dict(product_id=p,name='x',qty=3,price=5)])['id'];d=lambda:A('receipts.delete',id=r);par(d,d);bad+=qty(p)!=100
ok(bad==0,'подвійне видалення приходу',(bad,qty(p)))
o=order(p,1);A.j('orders.pay',id=o,amount=-60,account_id=AC);m=sql(f'select id from money where order_id={o} and amount>0')[0][0];x=A('orders.unpay',id=int(m));ok(x.status_code==422,'оплата видалена, а повернення лишилось',x.text[:80])
for z in (dict(qty=99999999,price=99999999),dict(qty='1e400',price=1),dict(qty=1,price='9'*30)):
    x=A('orders.save',client=cl,items=[dict(name='x',**z)]);ok(x.status_code==422 and 'исло' in x.text.encode().decode('unicode_escape','ignore')+x.json()['error'],'завелике число',(x.status_code,x.text[:80]))
# 6 права
A.j('users.save',name='Слабкий',login='weak1',**{'pass':'weak-pass-77'},role='manager',perms=[],active=1);W=C('weak1','weak-pass-77');ok(W.ok and W('boot').status_code==200,'вхід працівника')
k=A.j('contacts.save',name='З Авто',phone='0661112233')['id'];car=A.j('cars.save',contact_id=k,car='Audi A4',vin='WAUZZZ8K9BA000001')['id'];x=W('cars.delete',id=car);ok(x.status_code in(403,422) and sql(f'select id from contact_cars where id={car}'),'авто клієнта видаляє будь-хто',x.text[:80])
t1=A.j('tasks.save',text='моя справа')['id'];x=W('tasks.delete',id=t1);ok(x.status_code in(403,422),'чужу справу видаляє будь-хто',x.text[:80])
# 7 журнал
p=prod('TS-7',5);A.j('products.save',id=p,name='TS-7',sku='TS-7',price=155,qty_new=3);A.j('products.save',id=p,name='TS-7',sku='TS-7',price=155)
t_=lambda **f:[x['text'] for x in A.j('sec.log',**f)['rows']]
z=t_(q='TS-7');ok(len(z)==1 and 'залишок 5 → 3' in z[0] and 'ціна 100 → 155' in z[0],'журнал: ціна й залишок',z)
ok(any('Списано товар: 1 шт' in x for x in t_(kind='stock')),'журнал: списання');ok(all('идалено' in x or 'рибрано' in x for x in t_(kind='del')) and t_(kind='del'),'журнал: видалення',t_(kind='del')[:4])
for k in('in','money','set'): ok(t_(kind=k),'журнал '+k)
a=A.j('sec.log');ok(a['more'] and len(a['rows'])==50 and A.j('sec.log',before=a['rows'][-1]['id'])['rows'][0]['id']<a['rows'][-1]['id'],'журнал сторінками')
W.j('sec');ok(all(x['user']=='Слабкий' for x in W.j('sec.log',user=1)['rows']),'працівник бачить лише себе');ok(W('sec.log',kind="x' OR 1=1",q="%' OR '1").status_code==200,'журнал і лапки')
j=A.j('boot');print('знахідки: пройдено',N[0],'не пройдено',N[1])
