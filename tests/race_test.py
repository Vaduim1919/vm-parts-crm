exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import subprocess,threading
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
A=C('admin','test-pass-1');acc=A.j('boot')['accounts'][0]['id'];ST={s['code']:s['id'] for s in A.j('boot')['statuses'] if s['code']}
A.j('settings.save',np_key='npkey',np_pay='taken',np_acc=str(acc));W=[C('admin','test-pass-1') for _ in range(6)]
def par(f): T=[threading.Thread(target=f,args=(w,k)) for k,w in enumerate(W)];[t.start() for t in T];[t.join() for t in T]
def mk(st,ttn='',price=100,ph='0661230000',name='Іван Бондар',cid=None,qty=1,**x):
    i=A.j('orders.save',client=dict(name=name,phone=ph,**({'id':cid} if cid else {})),items=[dict(name='Товар '+(ttn or ph),qty=qty,price=price,cost=1)],ship='np',ship_city='Х',ship_wh='1',pay='cod',ttn=ttn,**x)['id']
    if st!='new': A.j('orders.status',id=i,status_id=ST[st])
    return i
G=lambda i:A.j('orders.get',id=i);code=lambda i:sql(f'select s.code from orders o join statuses s on s.id=o.status_id where o.id={i}')
bad=0
for r in range(4): # шість одночасних «Клієнт забрав і заплатив»
    i=mk('arrived');par(lambda w,k:w('orders.next',id=i,amount=100,account_id=acc,**{'from':'arrived'}));bad+=float(G(i)['paid'])!=100
ok(not bad,'наступний крок без подвійної оплати',bad);bad=0
for r in range(4): # відстеження з cron і кнопкою водночас
    t='2045000000%04d'%(900+r);i=mk('sent',t);R.post(M+'_tr',json={t:dict(StatusCode=9,RedeliverySum=100)});par(lambda w,k:w('np.track',id=i));bad+=float(G(i)['paid'])!=100
ok(not bad,'переказ НП раз',bad);bad=0
for r in range(6): # різні оплати одночасно: сума в замовленні дорівнює касі
    i=mk('sent',price=1000);par(lambda w,k:w('orders.pay',id=i,amount=10+k,account_id=acc));bad+=float(G(i)['paid'])!=75
ok(not bad,'оплата = каса',bad)
i=mk('taken');A.j('orders.pay',id=i,amount=100,account_id=acc);ok(code(i)=='done','забрав і заплатив → виконано',code(i));i=mk('taken');A.j('orders.pay',id=i,amount=40,account_id=acc);ok(code(i)=='taken','частина лишає')
# картка клієнта не переписується чужою людиною
a=mk('new',ph='0671110001',name='Олена Шевчук');c=G(a)['client_id'];b=mk('new',ph='0671110002',name='Сергій Кравець',cid=c);x=G(a)['client'];ok(x['name']=='Олена Шевчук' and x['phone'].replace(' ','').endswith('671110001') and G(b)['client_id']!=c,'чужий клієнт',x)
d=mk('new',ph='0671110003',name='Олена Шевчук',cid=c);ok(G(d)['client_id']==c,'новий номер тієї самої людини');e=mk('new',ph='0671110002',name='Сергій К',cid=c);ok(G(e)['client_id']==G(b)['client_id'],'номер іншої картки → та картка')
# більше штук після приходу: різниця має потрапити в закупівлю
i=mk('new',qty=1,ph='0671110009',ttn='УНІК77');p=G(i);A.j('orders.next',id=i,**{'from':'new'});it=G(i)['items'][0];A.j('purchase.receive',supplier_id=None,lines=[dict(item_id=it['id'],product_id=it['product_id'],name=it['name'],qty=1,price=50)]);o=G(i);ok(o['items'][0]['buy']=='got','прийнято',o['items'][0]['buy']);o['items'][0]['qty']=3;A.j('orders.save',id=i,client=o['client'],items=o['items']);ok(G(i)['items'][0]['buy']=='need','докупити',G(i)['items'][0]['buy'])
r=A('purchase.receive',supplier_id=None,lines=[dict(item_id=it['id'],product_id=it['product_id'],name=it['name'],qty=2,price=50)]);ok(r.status_code==200 and G(i)['items'][0]['buy']=='got','прийшла різниця',r.text[:200])
ok(not any(x['n'] for x in A.j('reports.audit')['checks'] if 'касі' in x['title'] or 'руху' in x['title']),'звірка')
print('одночасність: пройдено',N[0],'не пройдено',N[1])
