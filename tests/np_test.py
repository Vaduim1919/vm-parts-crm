exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import datetime as D
A=C('admin','test-pass-1');B=A.j('boot');S={x['code']:x['id'] for x in B['statuses']};cash=[a['id'] for a in B['accounts'] if a['kind']=='cash'][0];bank=[a['id'] for a in B['accounts'] if a['kind']=='bank'][0]
def sql(q): return subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
code=lambda i:[k for k,v in S.items() if v==A.j('orders.get',id=i)['status_id']][0]
bal=lambda i:[a['balance'] for a in A.j('boot')['accounts'] if a['id']==i][0]
A.j('settings.save',np_key='npkey');k=[0]
def mk(pay='cod',sum_=100,st='arrived'):
    k[0]+=1;t='5900%05d'%k[0];o=A.j('orders.save',client=dict(name='НП%d'%k[0],phone='06700000%02d'%k[0]),pay=pay,ttn=t,items=[dict(name='НП товар',sku='NPX',qty=1,price=sum_)])['id'];A.j('orders.status',id=o,status_id=S[st]);return o,t
tr=lambda t,**v:(R.post(M+'_tr',json={t:v if len(v)>1 else v['StatusCode']}),A.j('np.track'))
b=bal(bank);o,t=mk();tr(t,StatusCode=9);ok(code(o)=='done' and bal(bank)==b+100 and A.j('orders.get',id=o)['pays'][0]['note'].endswith(t),'забрав → гроші');A.j('np.track');ok(bal(bank)==b+100,'не двічі')
A.j('settings.save',np_acc=cash);b=bal(cash);o,t=mk();tr(t,StatusCode=9,RedeliverySum=60,AfterpaymentOnGoodsCost=0);ok(code(o)=='taken' and bal(cash)==b+60,'менший переказ, вибрана каса',(code(o),bal(cash)-b))
b=bal(cash);o,t=mk();tr(t,StatusCode=9,RedeliverySum=0,AfterpaymentOnGoodsCost='');ok(code(o)=='taken' and bal(cash)==b,'без накладеного');o,t=mk('fop');tr(t,StatusCode=9);ok(code(o)=='taken' and bal(cash)==b,'на рахунок: чекаємо людину')
A.j('settings.save',np_pay='paid');o,t=mk();tr(t,StatusCode=9);ok(code(o)=='taken' and bal(cash)==b,'чекаємо переказ');tr(t,StatusCode=11);ok(code(o)=='done' and bal(cash)==b+100,'переказ видано')
A.j('settings.save',np_pay='off');b=bal(cash);o,t=mk();tr(t,StatusCode=11);ok(code(o)=='taken' and bal(cash)==b,'вимкнено');A.j('settings.save',np_pay='taken')
o,t=mk();tr(t,StatusCode=103);ok(code(o)=='returning' and bal(cash)>=b,'повернення без грошей')
sql("insert into settings (k,v) values('ro_applied','\"2026-12-15 12:00:00\"') on duplicate key update v=values(v)");b=bal(cash)
for d,c,m in(('2026-10-01 10:00:00','done',0),('2026-12-14 10:00:00','taken',0),('2026-12-16 10:00:00','done',100)):
    o,t=mk();sql(f'update orders set legacy=1 where id={o}');tr(t,StatusCode=9,RecipientDateTime=d);ok(code(o)==c and bal(cash)==b+m,'старе '+d,(code(o),bal(cash)-b))
sql("delete from settings where k='ro_applied'")
mo=lambda ph,s,d:(lambda i:(sql(f"update orders set created_at='{d}' where id={i}"),i)[1])(A.j('orders.save',client=dict(name='Л',phone=ph),items=[dict(name='т',qty=1,price=s)])['id'])
a1=mo('0991000001',100,'2026-12-01 10:00:00');a2=mo('0991000001',300,'2026-12-10 10:00:00');a3=mo('0991000002',50,'2026-09-01 10:00:00')
D0=lambda n,ph,d,c:{'IntDocNumber':n,'Ref':'r','RecipientContactPhone':ph,'DateTime':d,'Cost':c}
R.post(M+'_docs',json=[D0('20450000000001','380991000001','2026-12-02 12:00:00',100),D0('20450000000002','380991000001','2026-12-11 12:00:00',300),D0('20450000000003','380991000002','2026-12-11 12:00:00',50),D0('20450000000004','','2026-12-11 12:00:00',50)])
R.post(M+'_lim',json={'n':3});r=A.j('np.link',back=0);T=lambda i:A.j('orders.get',id=i)['ttn'];ok((r['found'],r['linked'],r['left'])==(4,2,2) and (T(a1),T(a2),T(a3))==('20450000000001','20450000000002',''),'link',(r,T(a1),T(a2)));r=A.j('np.link',months=3);ok((r['linked'],r['was'])==(0,2),'повтор',r);ok(C('max','manager-1')('np.link').status_code==422,'доступ')
for n,(i,j) in enumerate(((a3,'{"id":7,"shipments":[{"number":"20450000000077"}]}'),(mo('0991000003',5,'2026-12-01 10:00:00'),'{"id":8,"manager_notes":"відпр. 2045 0000 0000 88 тел 380991000001"}'),(mo('0991000004',5,'2026-12-01 10:00:00'),'{"id":9,"x":"380991000001","y":2045000000009911}'))): sql(f"update orders set ext_cab='ro',ext_id='{7+n}' where id={i}");sql(f"insert into ro_raw (kind,ext_id,parent,json) values ('orders',{7+n},0,'{j}')")
ok(A.j('ro.ttn')['n']==2 and T(a3)=='20450000000077','з даних RO',sql("select ext_id,ttn from orders where ext_cab='ro'"))
print('нова пошта: пройдено',N[0],'не пройдено',N[1])
