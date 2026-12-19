# Випадкові дії з кількох рук одночасно, далі — чи сходяться склад, гроші, борги. Насіння: python3 fuzz_test.py 7
exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import random,threading,subprocess,collections,json
def sql(q):
    r=subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True)
    if r.returncode: raise SystemExit('SQL: '+r.stderr[:300])
    return [l.split('\t') for l in r.stdout.strip().split('\n') if l]
seed=int(sys.argv[1]) if len(sys.argv)>1 else 1;STEPS=int(sys.argv[2]) if len(sys.argv)>2 else 350
A=C('admin','test-pass-1');B=A.j('boot');ST=[s['id'] for s in B['statuses']];CODE={s['id']:s['code'] for s in B['statuses']};AC=[a['id'] for a in B['accounts']]
sup=[A.j('contacts.save',name=f'Постачальник {k}',is_supplier=1,is_client=0)['id'] for k in range(3)]
pr=[A.j('products.save',name=f'Деталь {k}',sku=f'FZ-{k}',price=100+k*10,cost=50+k)['id'] for k in range(8)]
st5=[];cnt=collections.Counter();bad=collections.Counter();lock=threading.Lock()
def w(th):
    r=random.Random(seed*100+th);c=C('admin','test-pass-1')
    def call(a,**d):
        x=c(a,**d)
        with lock:
            cnt[a+(' ok' if x.status_code==200 else ' ні')]+=1
            if x.status_code>=500 or x.status_code==400: st5.append((a,x.status_code,x.text[:160],json.dumps(d,ensure_ascii=False)[:300]))
            if x.status_code==422: bad[a+': '+x.json().get('error','')[:70]]+=1
        return x.json() if x.status_code==200 else None
    q=lambda:r.choice([1,1,1,2,3,0.5]);own=[]
    def anyo(): return r.choice(own) if own else 1
    def line(): k=r.randrange(8); return dict(product_id=pr[k],name=f'Деталь {k}',sku=f'FZ-{k}',qty=q(),price=r.choice([100,150.5,99.99,0]),cost=r.choice([50,33.33,0]))
    for _ in range(STEPS):
        o=r.random()
        if o<.16 or not own:
            x=call('orders.save',client=dict(name='Клієнт %d'%r.randrange(20),phone='06600000%02d'%r.randrange(20)),items=[line() for _ in range(r.randint(1,3))],ship=r.choice(['np','pickup','ukr']),pay=r.choice(['cod','fop','cash']),discount=r.choice([0,0,10.5,9999]),prepay=r.choice([0,0,50]),prepay_acc=r.choice(AC))
            if x: own.append(x['id'])
        elif o<.30:
            g=call('orders.get',id=anyo())
            if g:
                it=g['items']
                for i in it:
                    if r.random()<.4: i['qty']=q()
                    if r.random()<.2: i['price']=r.choice([10,200.25])
                if r.random()<.3 and len(it)>1: it.pop(r.randrange(len(it)))
                if r.random()<.3: it.append(line())
                call('orders.save',id=g['id'],ver=g.get('ver') if r.random()<.5 else None,client=g['client'],items=it,discount=r.choice([0,5,g['discount']]),ship=g['ship'],pay=g['pay'])
        elif o<.46: call('orders.status',id=anyo(),status_id=r.choice(ST+[s for s in ST if CODE[s] in('sent','taken','done')]*3))
        elif o<.56: i=anyo();g=call('orders.get',id=i);g and call('orders.next',id=i,amount=r.choice([0,100]),account_id=r.choice(AC),**{'from':CODE[g['status_id']]})
        elif o<.64: call('orders.pay',id=anyo(),amount=r.choice([10,100,55.55,-10]),account_id=r.choice(AC))
        elif o<.67:
            g=call('orders.get',id=anyo());p=(g or {}).get('pays') or []
            if p: call('orders.unpay',id=g['id'],money_id=r.choice(p)['id'],pay_id=r.choice(p)['id'])
        elif o<.74:
            g=call('orders.get',id=anyo())
            if g and g['items']: i=r.choice(g['items']);call('orders.return',id=g['id'],rets={str(i['id']):r.choice([0,1,i['qty']])},bad=r.randint(0,1),reason='x',refund=r.choice([0,0,20]),account_id=r.choice(AC))
        elif o<.84:
            g=call('orders.get',id=anyo()) if r.random()<.5 else None;L=[dict(product_id=pr[r.randrange(8)],name='Д',qty=q(),price=r.choice([40,61.11])) for _ in range(2)]
            if g: L=[dict(item_id=i['id'],product_id=i['product_id'],name=i['name'],qty=r.choice([i['qty'],1]),price=r.choice([40,70])) for i in g['items']]
            call('purchase.receive',supplier_id=r.choice(sup+[None]),lines=L,paid=r.choice([0,30]),account_id=r.choice(AC),hold=r.randint(0,1))
        elif o<.88:
            L=call('receipts.list');R_=(L or {}).get('rows') or []
            if R_: call('receipts.delete',id=r.choice(R_)['id']) if r.random()<.5 else (lambda g:g and g.get('items') and call('receipts.return',id=g['id'],lines={str(r.choice(g['items'])['id']):1},money=0))(call('receipts.get',id=r.choice(R_)['id']))
        elif o<.91: call('orders.delete',id=anyo())
        elif o<.94: call('products.save',id=r.choice(pr),price=120,qty_new=r.choice([None,3]))
        elif o<.97: call('money.save',type=r.choice(['in','out','transfer','supplier']),amount=r.choice([100,33.33]),account_id=r.choice(AC),to_id=r.choice(AC),contact_id=r.choice(sup),category='Інше')
        elif o<.975:
            z=r.random();k=r.choice(pr)
            if z<.3: call('products.writeoff',id=k,qty=1,note='x')
            elif z<.6:
                c_=call('counts.start')
                if c_: [call('counts.set',id=c_['id'],product_id=r.choice(pr),fact=r.randint(0,9)) for _ in range(3)];call('counts.scan',id=c_['id'],q='FZ-%d'%r.randrange(8));call(r.choice(['counts.close','counts.close','counts.cancel']),id=c_['id'],zero=r.randint(0,1))
            elif z<.75: call('receipts.edit',id=r.randint(1,60),supplier_id=r.choice(sup),date=r.choice(['2026-11-02','2026-02-31']))
            else: call('purchase.mark',ids=[r.randint(1,400) for _ in range(3)],buy=r.choice(['need','ordered','stock']),supplier_id=r.choice(sup))
        elif o<.985: call('orders.bulk',ids=[anyo(),anyo()],status_id=r.choice(ST))
        else:
            m=call('money.list');
            if m and m['rows']: call('money.delete',id=r.choice(m['rows'])['id'])
T=[threading.Thread(target=w,args=(k,)) for k in range(4)];[t.start() for t in T];[t.join() for t in T]
print('дій:',sum(cnt.values()));print({k:v for k,v in sorted(cnt.items())});print('відмови:',bad.most_common(25))
ok(not st5,'збої',st5[:6]);au=A.j('reports.audit')['checks']
for x in au:
    if x['title'] in('Залишок не дорівнює руху товару','Оплати замовлення не дорівнюють касі','Сума замовлення не дорівнює товарам'): ok(x['n']==0,x['title'],x['rows'][:4])
# рух за замовленням = відвантажене (qty-ret), якщо статус списує зі складу, інакше 0
x=sql("""select o.id,s.code,x.product_id,x.need,coalesce(m.q,0) from (select order_id,product_id,sum(qty-ret) need from order_items where product_id is not null group by 1,2) x join orders o on o.id=x.order_id join statuses s on s.id=o.status_id left join (select order_id,product_id,sum(qty) q from stock_moves where kind='order' group by 1,2) m on m.order_id=o.id and m.product_id=x.product_id where o.legacy=0 and abs(coalesce(m.q,0)+if(s.stock_out=1,x.need,0))>0.001""");ok(not x,'склад за замовленнями',x[:5])
x=sql("select id,paid from orders where paid<-0.009");ok(not x,'сплачено менше нуля',x[:5])
x=sql("select item_id,sum(if(bad=1,qty,0)) b,sum(qty) q,(select ret from order_items i where i.id=r.item_id) ret from returns r group by 1 having b<0 or b>q or (ret is not null and abs(q-ret)>0.001)");ok(not x,'повернення за рядками',x[:5])
x=sql("select m.order_id,m.product_id,sum(m.qty) from stock_moves m left join orders o on o.id=m.order_id where m.kind='order' and m.order_id is not null and (o.id is null or not exists(select 1 from order_items i where i.order_id=m.order_id and i.product_id=m.product_id)) group by 1,2 having abs(sum(m.qty))>0.001");ok(not x,'рух без товару в замовленні',x[:5])
bal={str(a['id']):float(a['balance']) for a in A.j('boot')['accounts']};x=[(a,s,bal[a]) for a,s in sql("select a.id,coalesce(sum(m.amount),0) from accounts a left join money m on m.account_id=a.id group by a.id") if abs(bal.get(a,0)-float(s))>0.009];ok(not x,'каси',x)
x=sql("select r.id,r.total,sum(i.qty*i.price) from receipts r join receipt_items i on i.receipt_id=r.id group by r.id having abs(r.total-sum(i.qty*i.price))>0.05") or [];ok(not x,'сума приходу',x[:4])
x=sql("select r.id from receipts r left join receipt_items i on i.receipt_id=r.id where i.id is null");ok(not x,'порожні приходи',x[:4])
x=sql("select m.id,m.kind from money m left join orders o on o.id=m.order_id where m.order_id is not null and o.id is null");ok(not x,'гроші без замовлення',x[:4])
x=sql("select id,ret,qty from order_items where ret<0 or ret>qty or qty<=0 or price<0 or cost<0");ok(not x,'позиції',x[:4])
x=sql("select p.id,p.qty,coalesce(c.s,0) from products p left join (select product_id,sum(qty) s from stock_moves group by 1) c on c.product_id=p.id where p.cost<0 or abs(p.qty-coalesce(c.s,0))>0.001");ok(not x,'товари',x[:4])
# повторне збереження нічого не змінює
df=[]
for i, in sql("select id from orders order by id desc limit 60"):
    k="select total,paid,profit,(select sum(qty) from stock_moves where order_id=%s) from orders where id=%s"%(i,i);a=sql(k);g=A.j('orders.get',id=int(i));y=A('orders.save',id=int(i),client=g['client'],items=g['items'],discount=g['discount'],ship=g['ship'],pay=g['pay'],fee=g.get('fee'))
    if y.status_code!=200: df.append((i,y.text[:120]))
    elif sql(k)!=a: df.append((i,a,sql(k)))
ok(not df,'повторне збереження',df[:5]);print('фаззер: пройдено',N[0],'не пройдено',N[1])
