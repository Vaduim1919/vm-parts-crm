exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
A=C('admin','test-pass-1');log=lambda:R.get(M+'_log').json()
A.j('settings.save',np_key='npkey',np_sender='snd',np_contact='cnt',np_phone='0631112233',np_city='В',np_city_ref='city-vn',np_wh='1',np_wh_ref='wh1')
P=lambda t:A.j('np.parse',text=t)
def eq(t,city,wh,sure=True):
    r=P(t);ok(r['city_ref']==city and r['wh_ref']==wh and r['sure']==sure,t,r)
eq('Чернівці НП11','cv','cv-11');eq('борщів  нп 1  тернопіл','bt','bt-1');eq('Миколаїв, відділення 5','mm','mm-5');eq('Миколаїв Львівська обл, відд. 5','ml','ml-5');eq('Харків поштомат 4455','city-kh','city-kh-p4455')
eq('м. Лозова (Харківська обл., Лозівський р-н.), №2 (до 30 кг): вул. 1-й мікрорайон, 17/4','lz','lz-2');eq('фільтр масла, Дніпро відділення 8','dn','dn-8');eq('Іванівка, відділення №1','i1','i1-1',False)
r=P('Чернівці НП 999');ok(not r['sure'] and 'немає відділення №999' in r['why'],'нема відділення',r);ok('Немає міста' in P('Абракадабра нп 1')['why'],'нема міста');ok('самовивіз' in P('Самовивіз')['why'],'самовивіз');ok(not P('Чернівці')['sure'],'без номера')
# Prom: кома в дужках, ref відділення
R.post(M+'_ord',json=[dict(id=77001,date_created='2026-12-18T10:00:00.000+02:00',client_first_name='Марія',client_last_name='Коваль',phone='+380671230077',status='pending',price='500 грн',products=[dict(sku='Q1',name='Дефлектор',quantity=1,price='500 грн')],delivery_option=dict(name='Нова Пошта'),payment_option=dict(name='Накладений платіж'),delivery_address='м. Лозова (Харківська обл., Лозівський р-н.), №2 (до 30 кг): вул. 1-й мікрорайон, 17/4',delivery_provider_data=dict(recipient_warehouse_id='aaaa1111-2222-3333-4444-555566667777'))])
A.j('settings.save',prom=[dict(name='VM',token='tok1abcdefgh',on=1)]);A.j('prom.sync');o=A.j('orders.list',q='0671230077')['rows'][0];o=A.j('orders.get',id=o['id']);ok(o['ship_city']=='м. Лозова, Харківська обл.' and o['ship_city_ref']=='lz' and o['ship_wh'].startswith('Відділення №2'),'Prom адреса',[o['ship_city'],o['ship_wh']]);R.post(M+'_ord',json=[])
# список і масові ТТН
A.j('purchase.receive',supplier_id=None,lines=[dict(name='Чохол',sku='CH-1',qty=20,price=100,sale=200)]);p=A.j('products.suggest',q='CH-1')[0]['id']
def mk(ph,city,wh,ship='np',qty=1):
    i=A.j('orders.save',client=dict(name='Іван Бондар',phone=ph),items=[dict(product_id=p,name='Чохол',sku='CH-1',qty=qty,price=200,cost=100)],ship=ship,pay='cod',ship_city=city,ship_wh=wh)['id'];A.j('orders.next',id=i,**{'from':'new'});return i
a,b,c,e=mk('0661110001','','Чернівці НП11'),mk('0661110002','Вінниця','відділення 35'),mk('0661110000','Харків','нп 3'),mk('0661110004','','','pickup')
L=A.j('ship.list')['pack'];ok([x['id'] for x in L]==[a,b,c,e] and L[0]['items'][0]['name']=='Чохол' and L[0]['box'] is None,'список',L[:1])
for i in(a,b,c): ok(A.j('np.resolve',id=i)['sure'],'resolve')
g=A.j('orders.get',id=a);ok(g['ship_city_ref']=='cv' and any('знайдено в довіднику' in x['text'] for x in g['events']),'збережено')
mkT=lambda i,**k:A('np.create',id=i,first='Іван',last='Бондар',phone=A.j('orders.get',id=i)['client']['phone'],weight=k.get('w',2),len=40,wid=25,hei=15,cost=200,cod=200,payer='Recipient')
ok(mkT(a).status_code==200 and mkT(b).status_code==200,'ttn');ok('Телефон' in mkT(c).json()['error'],'помилка лише своєї');ok(mkT(a).status_code==422,'двічі ні')
d=mk('0661110005','Вінниця','відділення 35');x=[o for o in A.j('ship.list')['pack'] if o['id']==d][0];ok(x['box']=={'weight':2,'len':40,'wid':25,'hei':15},'запамʼятав розмір',x['box']);d2=mk('0661110006','Вінниця','відділення 35',qty=2);ok([o for o in A.j('ship.list')['pack'] if o['id']==d2][0]['box'] is None,'дві шт без розміру')
r=A.s.get(U+f'api.php?a=label&ids={a},{b},{c}');ok(r.content[:4]==b'%PDF','наліпки разом');u=[l[0] for l in log() if 'printMarking' in l[0]][-1];ok(u.count('orders[]')==2 and 'type/pdf/apiKey/npkey' in u,'одним файлом',u)
r=A.j('np.registry',ids=[a,b,c]);ok(r['no']=='105-00012345' and r['n']==2,'реєстр',r);ok(A('np.registry',ids=[a,b]).status_code==422,'двічі в реєстр ні');q=[l[1] for l in log() if l[1].get('calledMethod')=='insertDocuments'][-1];ok(len(q['methodProperties']['DocumentRefs'])==2,'refs');ok(A.s.get(U+'api.php?a=registry&ref=reg-ref-1').content[:4]==b'%PDF' and A.s.get(U+'api.php?a=registry&ref=../x').status_code==422,'друк реєстру')
# давні
old=A.j('orders.save',client=dict(name='Давній',phone='0661119999'),items=[dict(name='Х',qty=1,price=10)],ship='np',pay='cod')['id'];sql(f"update orders set legacy=1,created_at='2025-12-10 10:00:00' where id={old}")
ids=lambda **f:[k['id'] for z in A.j('orders.board',**f)['cols'] for k in z['cards']];ok(old not in ids() and ids(focus='old')==[old] and old in ids(q='0661119999'),'давні окремо');ok(A.j('orders.board')['focus']['old']['n']==1 and sql(f'select status_id from orders where id={old}')==str(S['new'] if 'S' in globals() else sql("select id from statuses where code='new'")),'не змінено')
f=A.j('find',q=str(A.j('orders.get',id=b)['ttn']));ok(f[0]['id']==b and f[0]['x'],'точний пошук')
R.post(M+'_cnt',json=[]);print('відправка: пройдено',N[0],'не пройдено',N[1])
