exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import json
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
A=C('admin','test-pass-1');S={s['code']:s['id'] for s in A.j('boot')['statuses'] if s['code']}
sup=A.j('contacts.save',name='Вітол',is_supplier=1,is_client=0)['id']
def mk(ph,nm,q=1,**k): return A.j('orders.save',client=dict(name='Іван Бондар',phone=ph),items=[dict(name=nm,sku=nm,qty=q,price=200,cost=100,supplier_id=sup)],ship='np',pay='cod',**k)['id']
code=lambda i:{v:k for k,v in S.items()}[int(A.j('orders.get',id=i)['status_id'])]
def recv(i,**k): 
    it=A.j('orders.get',id=i)['items'];return A('purchase.receive',supplier_id=sup,lines=[dict(item_id=x['id'],product_id=x['product_id'],qty=x['qty'],price=100) for x in it],**k)
a=mk('0661110001','AA-1');ok(code(a)=='new','нове');recv(a);ok(code(a)=='pack','прихід з нового веде у відправку',code(a))
b=mk('0661110002','BB-1',5);A.j('orders.next',id=b,**{'from':'new'});ok(code(b)=='buy' and A.j('boot')['late']==0,'закупка')
A.j('orders.status',id=b,status_id=S['sent']);n=A.j('purchase.needs')['items'];ok([(x['buy'],float(x['qty'])) for x in n if x['order_id']==b]==[('late',5.0)] and A.j('boot')['late']==1,'без приходу',n)
p=A.j('orders.get',id=b)['items'][0]['product_id'];ok(float(A.j('products.get',id=p)['qty'])==-5,'мінус');d0=sql(f"select count(*) from receipts")
ok(recv(b).status_code==200,'прихід заднім числом');ok(float(A.j('products.get',id=p)['qty'])==0 and code(b)=='sent' and A.j('boot')['late']==0,'склад рівний, статус той самий')
q=json.dumps(A.j('debts'),ensure_ascii=False);ok('600' in q,'борг постачальнику 600',q[:300])
c=mk('0661110003','CC-1');A.j('orders.status',id=c,status_id=S['sent']);i=A.j('orders.get',id=c)['items'][0]['id'];A.j('purchase.mark',ids=[i],buy='stock');ok(A.j('boot')['late']==0 and code(c)=='sent','був на складі')
d=mk('0661110004','DD-1');A.j('orders.status',id=d,status_id=S['refused']);ok(A.j('boot')['late']==0,'відмова не рахується')
e=mk('0661110005','EE-1');recv(e);A.j('orders.status',id=e,status_id=S['buy']);k=[x for z in A.j('orders.board')['cols'] for x in z['cards'] if x['id']==e][0];ok(int(k['need_n'])==0,'картка знає');A.j('orders.next',id=e,**{'from':'buy'});ok(code(e)=='pack','до відправки')
old=mk('0661110006','FF-1');A.j('orders.status',id=old,status_id=S['sent']);sql(f'update orders set legacy=1 where id={old}');ok(A.j('boot')['late']==0,'старі з RO App не рахуються')
ok(all(x['n']==0 for x in A.j('reports.audit')['checks'] if x['title']=='Залишок не дорівнює руху товару'),'звірка')
# ТТН з кабінету самі
A.j('settings.save',np_key='npkey');ph='0661110077';f=mk(ph,'GG-1');recv(f)
php=lambda c:subprocess.run(['php','-r',"require '/home/claude/test/domains/vm/public_html/crm/app/boot.php';"+c],capture_output=True,text=True)
import datetime as dt
R.post(M+'_docs',json=[dict(IntDocNumber='20451000777777',Ref='r1',RecipientContactPhone='380661110077',CreateTime=dt.datetime.now().strftime('%Y-%m-%d %H:%M:%S'),Cost='200')]);r=php('NP::auto();');ok(A.j('orders.get',id=f)['ttn']=='20451000777777','ТТН підтягнулась',[r.stdout[-300:],r.stderr[-300:]]);R.post(M+'_docs',json=[])
print('закупка: пройдено',N[0],'не пройдено',N[1])
