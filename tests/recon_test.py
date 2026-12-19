# Чи сходяться цифри в різних місцях CRM після хаотичної роботи; чи відновлюється копія
exec(open('/home/claude/t/fuzz_test.py').read().split("def w(th)")[0].split("sup=[A.j")[0])
import time,glob,gzip
near=lambda a,b:abs(float(a)-float(b))<0.02
def allrows(a,**f):
    o=[];k=1
    while True:
        r=A.j(a,page=k,**f)['rows'];o+=r;k+=1
        if len(r)<50: return o
A.j('accounts.save',name='Інша каса') if len(AC)<3 else 0
# постачальники: список = борги = звірка
d={x['id']:float(x['debt']) for x in A.j('debts')['suppliers']}
for s in allrows('contacts.list',supplier=1):
    l=A.j('contacts.ledger',id=s['id'],supplier=1,all=1)['now'];ok(near(s['debt'],l) and near(d.get(s['id'],0),l),'борг постачальнику',(s['name'],s['debt'],d.get(s['id']),l))
# клієнти
ret={x[0] for x in sql("select distinct client_id from orders o join statuses s on s.id=o.status_id where s.code='returning' and o.paid<>0")}
bad=[]
for c in allrows('contacts.list'):
    l=A.j('contacts.ledger',id=c['id'],all=1);v=float(c['debt'])+float(c['road'])-float(c['adv'])
    if not near(v,l['now']): bad.append((c['id'],c['debt'],c['road'],c['adv'],l['now'],'returning' if str(c['id']) in ret else ''))
    if not near(l['rest'],0): bad.append((c['id'],'початок не нуль',l['rest']))
ok(not bad,'клієнт: список і звірка',(len(bad),bad[:6]))
# рух грошей
F=dict([('from','2026-01-01'),('to','2026-12-31')]);f=A.j('reports.flow',**F);bal={a['id']:float(a['balance']) for a in A.j('boot')['accounts']}
for a in f['accounts']: ok(near(a['end0'],bal.get(a['id'],a['end0'])),'рух = залишок каси',(a,bal.get(a['id'])))
net=sum(float(x['total']) for x in f['in'])-sum(float(x['total']) for x in f['out']);ok(near(net,sum(a['plus']+a['minus'] for a in f['accounts'])),'статті = рух',(net,))
# звіт
r=A.j('reports',**F);q=sql("select count(*),coalesce(sum(total),0),coalesce(sum(profit),0),coalesce(sum(cost),0),coalesce(sum(fee),0) from orders o join statuses s on s.id=o.status_id where s.stage='done'")[0]
ok(r['done']['n']==int(q[0]) and near(r['done']['total'],q[1]) and near(r['done']['profit'],q[2]),'звіт: виконані',(r['done'],q));ok(near(r['done']['total'],sum(float(x['total']) for x in r['managers'])),'звіт: менеджери');ok(near(float(q[1])-float(q[3])-float(q[4]),q[2]),'прибуток = сума − закупка − витрати',q)
ok(near(r['done']['total'],sum(float(x['total']) for x in r['sources'])),'звіт: джерела')
m=A.j('money.list',**F)['sum'];ok(near(m['plus']+m['minus'],net),'каса = рух',(m,net))
# замовлення: список = дошка
L=A.j('orders.list')['sum'];bo=A.j('orders.board');ok(L['n']>=sum(c['n'] for c in bo['cols']),'дошка',(L['n'],sum(c['n'] for c in bo['cols'])))
# копія під час роботи і відновлення
T=threading.Thread(target=lambda:[A('orders.save',client=dict(name='Під Час',phone='0660000099'),items=[dict(name='x',qty=1,price=100)],prepay=100,ship='np',pay='cod',prepay_acc=AC[0]) for _ in range(25)]);T.start();n=A.j('backup.make')['name'];T.join()
P=glob.glob('/home/claude/test/**/'+n,recursive=True)[0]
subprocess.run(['mariadb','-e','drop database if exists crm_r; create database crm_r'],check=True);x=subprocess.run(['mariadb','crm_r'],input=gzip.open(P).read(),capture_output=True);ok(x.returncode==0,'копія відновлюється',x.stderr[:200])
def q2(s): return subprocess.run(['mariadb','crm_r','-Ne',s],capture_output=True,text=True).stdout.strip()
t1=set(x[0] for x in sql('show tables'));t2=set(q2('show tables').split());ok(t1==t2,'усі таблиці в копії',t1^t2)
z=q2("select count(*) from orders o where abs(o.paid-o.paid0-coalesce((select sum(amount) from money m where m.order_id=o.id and m.kind='order'),0))>0.01");ok(z=='0','у копії оплати сходяться із замовленнями',z)
z=q2("select count(*) from money m left join orders o on o.id=m.order_id where m.order_id is not null and o.id is null");ok(z=='0','у копії немає грошей без замовлення',z)
n=A.j('backup.make')['name'];P=glob.glob('/home/claude/test/**/'+n,recursive=True)[0];subprocess.run(['mariadb','crm_r'],input=gzip.open(P).read());D=[t for t in t1-{'once','prices','ro_raw','sec_log','logins','settings'} if subprocess.run(['mariadb','-Ne',f'select * from crm.{t} order by 1'],capture_output=True).stdout!=subprocess.run(['mariadb','-Ne',f'select * from crm_r.{t} order by 1'],capture_output=True).stdout];ok(not D,'копія точна',D)
print('звірка: пройдено',N[0],'не пройдено',N[1])
