exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import datetime
A=C('admin','test-pass-1');B=A.j('boot');S={x['code']:x['id'] for x in B['statuses']};acc=B['accounts'][0]['id'];sup=B['suppliers'][0]['id']
def sql(q): return subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
P=lambda n,q,c,p:A.j('products.save',name='Т '+n,sku=n,cost=c,price=p,qty_new=q)['id']
Q=lambda i:A.j('products.get',id=i)['qty']
a,b=P('ST-A',10,100,200),P('ST-B',10,50,80)
o=A.j('orders.save',client=dict(name='Пов',phone='0501230099'),items=[dict(product_id=a,name='Т ST-A',qty=3,price=200,cost=100),dict(product_id=b,name='Т ST-B',qty=1,price=80,cost=50)])['id']
g=A.j('orders.get',id=o);i1,i2=[x['id'] for x in g['items']]
ok(A('orders.return',id=o,rets={i1:1}).status_code==422,'до відправки не можна')
A.j('orders.pay',id=o,amount=680,account_id=acc);A.j('orders.status',id=o,status_id=S['done']);ok((Q(a),Q(b))==(7,9),'списано')
bal=lambda:[x['balance'] for x in A.j('boot')['accounts'] if x['id']==acc][0];b0=bal()
A.j('orders.return',id=o,rets={i1:1},refund=200,account_id=acc);g=A.j('orders.get',id=o);ok((g['total'],g['paid'],g['cost'],g['profit'])==(480,480,250,230) and Q(a)==8 and bal()==b0-200,'повернення',(g['total'],g['paid'],g['cost'],g['profit'],Q(a)))
A.j('orders.return',id=o,rets={i2:1},bad=1);g=A.j('orders.get',id=o);ok(Q(b)==9 and g['total']==400 and A.j('products.get',id=b)['moves'][0]['kind']=='writeoff','брак',Q(b))
ok(A('orders.return',id=o,rets={i1:4}).status_code==422 and A('orders.return',id=o,rets={i1:1}).status_code==422 and A('orders.return',id=o,rets={},refund=9999,account_id=acc).status_code==422,'межі')
A.j('orders.return',id=o,rets={i1:0});ok(Q(a)==7 and A.j('orders.get',id=o)['total']==600,'відкат')
A.j('orders.return',id=o,rets={i1:3});A.j('orders.status',id=o,status_id=S['refused']);ok(Q(a)==10,'без подвійного',Q(a));A.j('orders.status',id=o,status_id=S['done']);ok(Q(a)==10,'знову')
ok(len(A.j('orders.list',returned=1)['rows'])==1,'фільтр')
x=A.j('orders.get',id=o);x['items'][0]['qty']=1;ok(A('orders.save',**x).status_code==422,'к-сть менша за повернуте')
# перенесене замовлення
sql(f"insert into orders (num,status_id,status_at,client_id,created_at,updated_at,closed_at,total,paid,paid0,cost,profit,legacy) values (90001,{S['done']},now(),{x['client_id']},now(),now(),now(),400,400,400,200,200,1)");l=int(sql("select id from orders where num=90001"));sql(f"insert into order_items (order_id,product_id,name,qty,price,cost,buy) values ({l},{a},'Т ST-A',2,200,100,'stock')");li=sql(f"select id from order_items where order_id={l}")
A.j('orders.return',id=l,rets={li:1},refund=200,account_id=acc);g=A.j('orders.get',id=l);ok((g['total'],g['paid'],g['profit'])==(200,200,100) and Q(a)==11,'старе замовлення',(g['total'],g['paid'],g['profit'],Q(a)))
A.j('orders.return',id=l,rets={li:0});ok(Q(a)==10 and A.j('orders.get',id=l)['profit']==200,'старе: відкат')
# постачальнику
debt=lambda:[c['debt'] for c in A.j('contacts.list',supplier=1)['rows'] if c['id']==sup][0];d0=debt()
r=A.j('purchase.receive',supplier_id=sup,lines=[dict(product_id=b,qty=5,price=50)]);ri=A.j('receipts.get',id=r['id'])['items'][0]['id'];ok(Q(b)==14 and debt()==d0+250,'прихід')
z=A.j('receipts.return',id=r['id'],lines={ri:2});ok(Q(b)==12 and debt()==d0+150 and A.j('receipts.get',id=z['id'])['total']==-100,'постачальнику',(Q(b),debt()-d0))
ok(A('receipts.return',id=r['id'],lines={ri:4}).status_code==422 and A('receipts.return',id=z['id'],lines={ri:1}).status_code==422 and A('receipts.delete',id=r['id']).status_code==422,'межі пост.')
z2=A.j('receipts.return',id=r['id'],lines={ri:3},refund=150,account_id=acc);ok(debt()==d0+150 and Q(b)==9,'грошима',debt()-d0);A.j('receipts.delete',id=z['id']);ok(Q(b)==11 and debt()==d0+250,'скасовано')
# списання
w=A.j('reports')['off'];A.j('products.writeoff',id=a,qty=2,note='бій');ok(Q(a)==8 and A.j('reports')['off']==w+200,'списання');ok(A('products.writeoff',id=a,qty=99).status_code==422 and A('products.writeoff',id=a,qty=0).status_code==422,'списання межі')
# переоблік
c=A.j('counts.start')['id'];n=len(A.j('counts.get',id=c)['rows']);A.j('counts.set',id=c,product_id=a,fact=5);A.j('counts.scan',id=c,q='st b');ok(A.j('counts.scan',id=c,q='ST-B')['fact']==2 and Q(a)==8,'рахунок');ok(A('counts.scan',id=c,q='нема').status_code==422,'скан')
A.j('purchase.receive',lines=[dict(product_id=a,qty=1,price=100)]);A.j('counts.close',id=c);ok((Q(a),Q(b))==(6,2),'закрито, прихід під час переобліку враховано',(Q(a),Q(b)));ok(A('counts.close',id=c).status_code==422 and A('counts.set',id=c,product_id=a,fact=1).status_code==422 and len(A.j('counts.get',id=c)['rows'])==2,'вдруге')
c=A.j('counts.start',supplier_id=sup)['id'];A.j('counts.close',id=c,zero=1);ok(Q(b)==0 and sql(f"select count(*) from products where supplier_id={sup} and active=1 and qty<>0")=='0' and Q(a)!=0 or Q(a)==0,'обнулення');c=A.j('counts.start')['id'];A.j('counts.cancel',id=c);ok(all(x['id']!=c for x in A.j('counts.list')['rows']),'видалено')
ok(sql("select count(*) from products p where abs(p.qty-(select coalesce(sum(qty),0) from stock_moves m where m.product_id=p.id))>0.001")=='0','склад = сума рухів')
# зарплата
me=B['me']['id'];mon=datetime.date.today().strftime('%Y-%m');A.j('payroll.rate',id=me,pay_pct=10,pay_fix=1000,pay_base='profit');r=[x for x in A.j('payroll',month=mon)['rows'] if x['id']==me][0];ok(r['acc']==round(max(0,r['profit'])*.1+1000,2),'нараховано',r);A.j('payroll.pay',staff_id=me,month=mon,amount=300,account_id=acc);r2=[x for x in A.j('payroll',month=mon)['rows'] if x['id']==me][0];ok(r2['paid']==300 and r2['left']==round(r['acc']-300,2),'виплата')
M=C('max','manager-1');ok(M('payroll').status_code==422 and M('payroll.rate',id=2,pay_pct=99).status_code==422 and M('payroll.pay',staff_id=2,month=mon,amount=1,account_id=acc).status_code==422 and 'pay_pct' not in str(M.j('boot')),'доступ')
A.j('settings.save',markup=[{'to':'','pct':20},{'to':500,'pct':40},{'to':9,'pct':0}]);ok(A.j('boot')['markup']==[{'to':500,'pct':40},{'to':0,'pct':20}],'націнка',A.j('boot')['markup'])
for t in('invoice','warranty'): h=A.s.get(U+f'print.php?t={t}&id={o}');ok(h.status_code==200 and 'ST-A' not in h.text,'друк')
print('склад: пройдено',N[0],'не пройдено',N[1])
