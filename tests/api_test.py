import requests,sys,subprocess,os
U='http://127.0.0.1:8090/';M='http://127.0.0.1:8091/'
R=requests.Session();R.trust_env=False
N=[0,0]
def ok(c,t,x=''):
    N[0 if c else 1]+=1
    if not c: print('FAIL',t,x)
class C:
    def __init__(s,l,p):
        s.s=requests.Session();s.s.trust_env=False;s.s.headers['X-CRM']='1';r=s('login',login=l,**{'pass':p});s.ok=r.status_code==200
        if s.ok: s.s.headers['X-CRM']=r.json()['csrf']
    def __call__(s,a,**d): return s.s.post(U+'api.php?a='+a,json=d)
    def j(s,a,**d):
        r=s(a,**d)
        if r.status_code!=200: print('ERR',a,r.status_code,r.text[:300]); ok(False,a)
        return r.json()
A=C('admin','test-pass-1');R.post(M+'_cnt',json=[]);ok(A.ok,'login');ok(not C('admin','bad').ok,'bad login')
b=A.j('boot');S={x['code']:x['id'] for x in b['statuses']};acc={a['name']:a['id'] for a in b['accounts']};cash,fop=acc['Готівка'],acc['Рахунок ФОП']
ok(R.post(U+'api.php?a=boot',json={},headers={'X-CRM':'1'}).status_code==401,'no auth')
x=requests.Session();x.trust_env=False;x.cookies.update(A.s.cookies);ok(x.post(U+'api.php?a=orders.save',json={},headers={'X-CRM':'1'}).status_code==403,'csrf')
sup=A.j('contacts.save',name='BEG AUTO',phone='0671112233',is_supplier=1,is_client=0)['id'];sup2=A.j('contacts.save',name='Vitol',is_supplier=1,is_client=0)['id']
qty=lambda p:A.j('products.get',id=p)['qty']
bal=lambda i:next(a['balance'] for a in A.j('money.list')['accounts'] if a['id']==i)
O=lambda i:A.j('orders.get',id=i)
code=lambda i:next(c for c,v in S.items() if v==O(i)['status_id'])
# прихід вручну
r=A.j('purchase.receive',supplier_id=sup,invoice='77',lines=[dict(name='Фільтр оливний WL7200',sku='WL-7200',qty=5,price=100,sale=180)],paid=200,account_id=cash)
p1=A.j('products.suggest',q='wl7200')[0];ok(p1['qty']==5 and p1['cost']==100 and p1['price']==180,'receipt',p1);ok(bal(cash)==-200,'paid sup',bal(cash))
s=[c for c in A.j('contacts.list',supplier=1)['rows'] if c['id']==sup][0];ok(s['debt']==300,'sup debt',s)
# замовлення зі складу -> післяплата
o1=A.j('orders.save',client=dict(name='Іван Бондар',phone='+380 (63) 105-11-22'),items=[dict(product_id=p1['id'],name=p1['name'],sku=p1['sku'],qty=2,price=180,cost=100)],source='OLX',ship='np',pay='cod',ship_city='Харків',ship_wh='Відділення 5',discount=10,fee=0)['id']
o=O(o1);ok(o['total']==350 and o['profit']==150 and o['items'][0]['buy']=='stock','order calc',o);ok(o['client']['phone']=='063 105 11 22','phone',o['client'])
ok(A.j('products.get',id=p1['id'])['reserved']==2,'reserve')
A.j('orders.next',id=o1);ok(code(o1)=='pack','route pack',code(o1));ok(qty(p1['id'])==5,'not yet out')
A.j('orders.next',id=o1,**{'from':'pack','ttn':'2045 1111 2222 33'});ok(code(o1)=='sent' and qty(p1['id'])==3,'sent out');ok(O(o1)['ttn']=='20451111222233','ttn')
A.j('orders.next',id=o1);A.j('orders.next',id=o1,amount=0);ok(code(o1)=='taken','taken');
A.j('orders.next',id=o1,amount=350,account_id=fop);ok(code(o1)=='done' and bal(fop)==350,'done');ok(O(o1)['closed_at'],'closed')
ok(A('orders.next',id=o1).status_code==422,'no next after done')
# товар, якого нема
o2=A.j('orders.save',client=dict(name='Олег',phone='0501112244'),items=[dict(name='Радіатор 732.0',sku='7320',qty=1,price=2500,cost=1700,supplier_id=sup2),dict(product_id=p1['id'],name='Фільтр',sku='WL-7200',qty=1,price=180,cost=100)],ship='pickup',pay='cash')['id']
A.j('orders.next',id=o2);ok(code(o2)=='buy','buy');n=A.j('purchase.needs')['items'];ok(len(n)==1 and n[0]['supplier']=='Vitol','needs',n)
A.j('purchase.mark',ids=[n[0]['id']],buy='ordered');ok(code(o2)=='wait','wait');ok(A('orders.next',id=o2).status_code==422,'wait needs receive')
A.j('purchase.receive',supplier_id=sup2,lines=[dict(item_id=n[0]['id'],product_id=n[0]['product_id'],qty=1,price=1650)]);o=O(o2);ok(code(o2)=='pack' and o['items'][0]['cost']==1650 and o['items'][0]['buy']=='got','received',o['items']);ok(o['profit']==2680-1750,'profit upd',o['profit'])
ok(A('purchase.receive',supplier_id=sup2,lines=[dict(item_id=n[0]['id'],qty=1,price=1)]).status_code==422,'double receive')
A.j('orders.next',id=o2,amount=2680,account_id=cash);ok(code(o2)=='done' and qty(n[0]['product_id'])==0 and qty(p1['id'])==2,'pickup done')
# відмова повертає товар
o3=A.j('orders.save',client=dict(name='Олег',phone='0501112244'),items=[dict(product_id=p1['id'],name='Фільтр',sku='WL-7200',qty=2,price=180,cost=100)])['id']
A.j('orders.status',id=o3,status_id=S['sent']);ok(qty(p1['id'])==0,'out 0');A.j('orders.status',id=o3,status_id=S['returning']);ok(qty(p1['id'])==0,'returning');A.j('orders.next',id=o3);ok(code(o3)=='refused' and qty(p1['id'])==2 and O(o3)['profit']==0,'refused back')
ok(O(o3)['client']['id']==O(o2)['client']['id'],'same client');ok(O(o3)['client']['refused']==1,'refused cnt')
# правка після відправки, версії
o4=A.j('orders.save',client=dict(name='Ніна',phone='0671234567'),items=[dict(product_id=p1['id'],name='Фільтр',sku='WL-7200',qty=1,price=180)])['id'];A.j('orders.status',id=o4,status_id=S['sent']);ok(qty(p1['id'])==1,'q1')
o=O(o4);o['items'][0]['qty']=2;A.j('orders.save',**o);ok(qty(p1['id'])==0,'edit qty syncs');ok(A('orders.save',**o).status_code==422,'stale ver')
ok(A('orders.delete',id=o2).status_code==422,'delete paid');A.j('orders.delete',id=o4);ok(qty(p1['id'])==2,'delete returns')
m=[x for x in O(o1)['pays']][0];A.j('orders.unpay',id=m['id']);ok(O(o1)['paid']==0 and bal(fop)==0,'unpay');A.j('orders.pay',id=o1,amount=350,account_id=fop)
# скасування приходу
rc=A.j('receipts.list')['rows'];ok(rc[0]['total']==1650,'rc');
# каси
A.j('money.save',type='out',account_id=cash,amount='1 000,50',category='Реклама');A.j('money.save',type='transfer',account_id=cash,to_id=fop,amount=500);A.j('money.save',type='fix',account_id=cash,amount=10000);ok(bal(cash)==10000 and bal(fop)==850,'money',(bal(cash),bal(fop)))
rp=A.j('reports');ok(rp['done']['n']==2 and rp['done']['total']==3030 and rp['expense']==1000.5 and rp['refused']==1,'report',rp['done']);ok(abs(rp['net']-(150+930-1000.5))<.01,'net',rp['net'])
# звернення
l=A.j('leads.save',name='Петро',phone='0931112233',text='килимки',remind_at='2026-12-01T10:00')['id'];ok(A.j('boot')['due']==1,'due');A.j('leads.save',id=l,status='lost',reason='Дорого');ok(A.j('boot')['due']==0,'due0')
# права
A.j('users.save',name='Макс',login='max',**{'pass':'manager-1'},role='manager',perms=[],active=1);G=C('max','manager-1')
for a in ('money.list','reports','settings','receipts.list','backup.make'): ok(G(a).status_code==422,'perm '+a)
ok('cost' not in G.j('orders.get',id=o1) and 'cost' not in G.j('orders.get',id=o1)['items'][0],'hide cost');ok('cost' not in G.j('products.list')['rows'][0],'hide cost p');ok(G('orders.delete',id=o1).status_code==422 and G('users.save',name='x',login='y',**{'pass':'12345678'},role='owner').status_code==422,'perm del')
o5=G.j('orders.save',client=dict(name='Без ціни',phone='0681112233'),items=[dict(product_id=p1['id'],name='Фільтр',sku='WL-7200',qty=1,price=200,cost=1)])['id'];ok(O(o5)['items'][0]['cost']==100,'mgr cost',O(o5)['items'])
g=G.j('orders.get',id=o5);G.j('orders.save',**g);ok(O(o5)['items'][0]['cost']==100,'mgr keeps cost')
ok(G.s.get(U+'api.php?a=export&kind=money').status_code==422,'export perm');ok(b'\xef\xbb\xbf' in A.s.get(U+'api.php?a=export&kind=orders').content[:3],'csv')
# Нова Пошта
A.j('settings.save',np_key='npkey');snd=A.j('np.senders')[0];A.j('settings.save',np_sender=snd['sender'],np_contact=snd['contact'],np_phone=snd['phone'],np_city='Вінниця',np_city_ref='city-vn',np_wh='1',np_wh_ref='wh1',tg_token='tgt',tg_chat='77')
ok(A.j('settings')['settings']['np_key']=='••••pkey','masked')
ok(A.j('np.cities',q='Він')[0]['ref']=='city-vn' and A.j('np.warehouses',city='city-vn',q='')[1]['postomat'],'np dict')
A.j('orders.next',id=o5);t=A.j('np.create',id=o5,first='Іван',last='Бондар',phone='0681112233',city_ref='city-kh',wh_ref='wh1',weight=1,len=30,wid=20,hei=10,cost=200,cod=200);ok(t['ttn']=='20451000000001','np create')
lg=[x for x in R.get(M+'_log').json() if x[1].get('modelName')=='InternetDocument'][-1][1]['methodProperties'];ok(lg['BackwardDeliveryData'][0]['RedeliveryString']=='200' and lg['RecipientsPhone']=='380681112233' and lg['CitySender']=='city-vn','np body',lg)
ok(code(o5)=='pack','still pack')
for c,e in ((5,'sent'),(7,'arrived'),(5,'arrived'),(9,'done')): R.post(M+'_tr',json={'20451000000001':c});A.j('np.track');ok(code(o5)==e,'track %s'%c,code(o5))
o6=A.j('orders.save',client=dict(name='Оплачений',phone='0681112299'),items=[dict(name='X',sku='X1',qty=1,price=50)],ttn='777')['id'];A.j('orders.pay',id=o6,amount=50,account_id=fop);A.j('orders.status',id=o6,status_id=S['sent']);R.post(M+'_tr',json={'777':9});A.j('np.track');ok(code(o6)=='done','prepaid autodone',code(o6))
o7=A.j('orders.save',client=dict(name='Відмова',phone='0681112298'),items=[dict(name='X',sku='X1',qty=1,price=50)],ttn='888')['id'];A.j('orders.status',id=o7,status_id=S['arrived']);R.post(M+'_tr',json={'888':103});A.j('np.track');ok(code(o7)=='returning','ret')
# Prom
P=dict(id=555001,date_created='2026-12-16T18:00:00.000+02:00',client_first_name='Марія',client_last_name='Коваль',phone='+380671230000',status='pending',price='1 756,50 грн',client_notes='терміново',products=[dict(id=1,sku='WL 7200',name='Фільтр оливний',quantity=2,price='180 грн'),dict(id=2,sku='STH-1',name='Олива 5W-40',quantity=1.0,price='1 396,50 грн')],delivery_option=dict(id=1,name='Нова Пошта'),delivery_address='Київ, Відділення №3',delivery_provider_data=dict(recipient_warehouse_id='wh9',declaration_number=None),payment_option=dict(id=2,name='Пром-оплата'),cpa_commission=dict(amount='45.20'))
R.post(M+'_ord',json=[P]);A.j('settings.save',prom=[dict(name='VM Auto parts',token='tok1abcdefgh',on=1),dict(name='Parts Store',token='badtoken',on=1)])
r=A.j('prom.sync');ok(r['new']==1 and len(r['errors'])==1,'prom sync',r);r=A.j('prom.sync');ok(r['new']==0,'prom dup',r)
o=A.j('orders.list',q='555001')['rows'][0];o=O(o['id']);ok(o['total']==1756.5 and o['pay']=='prom' and o['fee']==45.2 and o['source']=='VM Auto parts' and o['ship_city']=='Київ' and o['items'][0]['product_id']==p1['id'] and o['client']['name']=='Марія Коваль','prom order',o)
P['status']='canceled';R.post(M+'_ord',json=[P]);A.j('prom.sync');ok(O(o['id'])['alert']=='Скасовано на Prom','prom cancel');ok(A.j('orders.board')['focus']['alert']['n']==1,'focus')
ok(any('sendMessage' in x[0] and 'Марія' in x[1]['text'] for x in R.get(M+'_log').json()),'tg')
st=A.j('settings');ok(all('tok1abc' not in str(v) for v in st['settings'].values()),'prom token hidden');A.j('settings.save',prom=st['settings']['prom']);A.j('prom.sync');ok(A.j('settings')['settings']['prom'][0]['error']=='','token kept')
# дошка, пошук
bd=A.j('orders.board');ok(sum(c['n'] for c in bd['cols'])>=2,'board');ok(len(A.j('orders.list',q='0671230000')['rows'])==1 and len(A.j('orders.list',q='Коваль')['rows'])==1 and len(A.j('orders.list',q='20451000000001')['rows'])==1,'search')
for f in ('stuck','debt','nottn','alert'): A.j('orders.board',focus=f)
for k in ('products','contacts','money','receipts'): ok(A.s.get(U+'api.php?a=export&kind='+k).status_code==200,'exp '+k)
for t in ('invoice','warranty'): h=A.s.get(U+f'print.php?t={t}&id={o1}');ok(h.status_code==200 and ('триста п’ятдесят гривень' in h.text)==(t=='invoice'),'print '+t)
# копія та cron
bk=A.j('backup.make')['name'];z=A.s.get(U+'api.php?a=backup.get&name='+bk);ok(z.content[:2]==b'\x1f\x8b','backup');open('/tmp/b.sql.gz','wb').write(z.content)
ok(A.s.get(U+'api.php?a=backup.get&name=../config.php').status_code==422,'trav')
c=subprocess.run(['php','/home/claude/test/domains/vm/public_html/crm/cron.php'],capture_output=True,text=True);ok(c.returncode==0 and not c.stdout+c.stderr,'cron',c.stdout+c.stderr);ok(A.j('settings')['cron'],'cron mark')
# файли
png=open('/home/claude/crm/assets/icon-192.png','rb').read();r=A.s.post(U+'api.php?a=files.upload',data={'id':o1},files={'file':('фото.png',png)});ok(r.status_code==200,'file',r.text);f=O(o1)['files'][0];ok(A.s.get(U+f"api.php?a=file&id={f['id']}").content==png,'file get');r=A.s.post(U+'api.php?a=files.upload',data={'id':o1},files={'file':('x.png',b'<?php echo 1;')});ok(r.status_code==422,'bad file')
r=A('me.pass',old='x',new='test-pass-2');ok(r.status_code==422,'pw')
# інваріант: залишок = сума рухів
q=subprocess.run(['mariadb','crm','-N','-e','select count(*) from products p where p.qty<>(select coalesce(sum(qty),0) from stock_moves m where m.product_id=p.id)'],capture_output=True,text=True).stdout.strip();ok(q=='0','ledger',q)
print('пройдено',N[0],'не пройдено',N[1])
