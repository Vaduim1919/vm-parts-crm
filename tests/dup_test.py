exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
A=C('admin','test-pass-1')
def sql(q): return subprocess.run(['mariadb','crm','--default-character-set=utf8mb4','-Ne',q],capture_output=True,text=True).stdout.strip()
def P(i,ph,price,at='2026-12-16T18:00:00.000+02:00'): return dict(id=i,date_created=at,client_first_name='К',client_last_name=str(i),phone=ph,status='pending',price=str(price),client_notes='',products=[dict(id=1,sku='D%s'%i,name='Т%s'%i,quantity=1,price=str(price))],delivery_option=dict(id=1,name='Нова Пошта'),delivery_address='Київ, Відділення №3',delivery_provider_data=dict(recipient_warehouse_id='wh9',declaration_number=None),payment_option=dict(id=2,name='x'),cpa_commission=dict(amount='1'))
BASE=[(c['title'],c['n']) for c in A.j('reports.audit')['checks'][1:4]]
st=sql("select id from statuses where code='sent'")
def ro(n,ph,total,disc=0,at='2026-12-16 18:30:00'):
    c=A.j('contacts.save',name='РО%s'%n,phone=ph)['id'] if not sql(f"select id from contacts where phone_n='38{ph}'") else sql(f"select id from contacts where phone_n='38{ph}'")
    sql(f"insert into orders (num,status_id,status_at,client_id,total,discount,legacy,ext_cab,ext_id,created_at,updated_at,ttn) values ({n},{st},'{at}',{c},{total},{disc},1,'ro','{n}','{at}','{at}','20450000{n}')")
A.j('settings.save',prom=[dict(name='VM Auto parts',token='tok1abcdefgh',on=1)])
# було до оновлення: Prom раніше за RO App
R.post(M+'_ord',json=[P(1,'+380661110001',1384.2),P(2,'+380661110002',1632.1),P(3,'+380661110002',1632.1,'2026-12-16T18:10:00.000+02:00'),P(4,'+380661110004',500)]);A.j('prom.sync')
ro(70001,'0661110001',1384);ro(70002,'0661110002',1632);ro(70004,'0661110004',700)
sql("update orders set ttn='2045000070001',ship='np' where legacy=0 and ext_id='1'");ro(70007,'0661110007',77);R.post(M+'_ord',json=[P(7,'+380661110008',77)]);A.j('prom.sync');c=A.j('reports.audit')['checks'][0];ok(c['n']==2 and c['act']=='prom.merge','знайдено дублі',c)
K=C('max','manager-1');ok(K('prom.merge').status_code==422,'доступ')
ok(A.j('prom.merge')['n']==2 and A.j('reports.audit')['checks'][0]['n']==0,'обʼєднано');ok(sql("select count(*) from orders where legacy=0 and ext_id in('1','2','3','4')")=='2' and sql("select count(*) from orders where num in(70001,70002) and prom_ref is not null and ttn<>''")=='2','лишилось',sql("select num,ext_id,prom_ref from orders where ext_id in('1','2','3','4') or num>70000"))
ok(A.j('prom.sync')['new']==0,'не повертаються');ok(all(c['n']==0 for c in A.j('reports.audit')['checks'][1:4] if c['title']!='Мінусовий залишок'),'залишки й каса',[(c['title'],c['n']) for c in A.j('reports.audit')['checks']])
# нове: RO App раніше
ro(70005,'0661110005',888);R.post(M+'_ord',json=[P(5,'+380661110005',888),P(6,'+380661110006',10)]);ok(A.j('prom.sync')['new']==1 and sql("select prom_ref is not null from orders where num=70005")=='1','не створює дубль')
x=P(5,'+380661110005',888);x['status']='canceled';R.post(M+'_ord',json=[x]);A.j('prom.sync')
print(BASE)
print('дублі: пройдено',N[0],'не пройдено',N[1])
