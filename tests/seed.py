import subprocess,random
exec(open('api_test.py').read().split("A=C('admin'")[0])
A=C('admin','test-pass-1');random.seed(4)
A.j('users.save',name='Максим Ч',login='max',**{'pass':'manager-1'},role='manager',perms=['stock'],active=1)
sup=[A.j('contacts.save',name=n,phone=p,is_supplier=1,is_client=0)['id'] for n,p in(('BEG AUTO','0670001122'),('Юнік Трейд','0670001133'),('Vitol','0970001144'))]
b=A.j('boot');S={x['code']:x['id'] for x in b['statuses']};acc=[a['id'] for a in b['accounts']]
for a,m in zip(acc,(24300,118450,6200)): A.j('money.save',type='fix',account_id=a,amount=m)
P=[('Олива моторна STALHART VELUM W 5W-40 4 л','745336',1500,1756,1,6),('Чохол на кермо Vitol сірий, розмір M','VLOD-F101',283,420,2,3),('Вітровики Renault Megane 3 універсал 2008-2016, 4 шт','HIC-RN45',610,890,0,0),('Акумулятор 60Ah 540A R+ євро','BAT-60R',2150,2590,0,4),('Гальмівні колодки передні VW Passat B8','GDR-2044',720,1080,1,0),('Радіатор охолодження Skoda Octavia A5 1.9 TDI','SRL-6522',1890,2640,1,0),('Щітки склоочисника каркасні 600/480 мм','VN-6048',145,230,2,14)]
ids=[]
for n,s,c,p,sp,q in P:
    i=A.j('products.save',name=n,sku=s,cost=c,price=p,supplier_id=sup[sp],place='A-%d'%len(ids),min_qty=5 if s=='745336' else 0)['id'];ids.append(i)
A.j('purchase.receive',supplier_id=sup[1],invoice='УТ-5512',lines=[dict(product_id=ids[0],qty=12,price=1500)],paid=0)
A.j('purchase.receive',supplier_id=sup[0],lines=[dict(product_id=ids[3],qty=9,price=2150),dict(product_id=ids[2],qty=5,price=610)],paid=15000,account_id=acc[1])
A.j('purchase.receive',supplier_id=sup[2],lines=[dict(product_id=ids[6],qty=20,price=145),dict(product_id=ids[1],qty=5,price=283)])
N=['Андрій Мельник','Олена Шевчук','Сергій Кравець','Наталя Бойко','Юрій Гончар','Ігор Лисак','Віктор Поліщук','Оксана Руденко','Роман Ткач','Дмитро Савчук','Павло Коваленко','Ірина Мороз','Богдан Лисенко','Тарас Олійник','Світлана Кравчук','Максим Дяченко','Олег Панчук','Анна Білик']
CT=['Київ','Львів','Одеса','Харків','Хмельницький','Чернівці','Житомир','Полтава']
fl=['new','new','new','buy','buy','wait','pack','pack','sent','sent','sent','sent','arrived','arrived','arrived','taken','taken','returning']+['done']*14+['refused']*2
for k,c in enumerate(fl):
    it=[[4,5][k%2]] if c in('buy','wait') else [random.choice([0,1,2,3,6])]
    if c=='new' and k==0: it=[3,6]
    o=A.j('orders.save',client=dict(name=N[k%18],phone='09%d12345%02d'%(5+k%4,k%18)),items=[dict(product_id=ids[i],name=P[i][0],sku=P[i][1],qty=1,price=P[i][3],cost=P[i][2],supplier_id=sup[P[i][4]]) for i in it],source=['VM Auto parts','Parts Store','OLX','Сайт','Instagram'][k%5],ship='pickup' if k==6 else 'np',pay=['cod','fop','cod','prom'][k%4],ship_city=CT[k%8],ship_wh='Відділення №%d'%(k+2),car=['Skoda Octavia A5 2008','VW Passat B8','',''][k%4],note=['','Передзвонити після 17:00','','','','Терміново'][k%6],fee=[0,45,0,60][k%4])['id']
    if c=='new': continue
    if c in('sent','arrived','taken','returning','done') and k%4 in(1,3): A.j('orders.pay',id=o,amount=A.j('orders.get',id=o)['total'],account_id=acc[1])
    if c!='buy' or 1:
        A.j('orders.status',id=o,status_id=S[c])
    if c=='wait': A.j('purchase.mark',ids=[i['id'] for i in A.j('orders.get',id=o)['items']],buy='ordered')
    if c=='done':
        g=A.j('orders.get',id=o)
        if g['total']>g['paid']: A.j('orders.pay',id=o,amount=g['total'],account_id=acc[0])
    subprocess.run(['mariadb','crm','-e',"update orders set created_at=created_at - interval %d day, closed_at=closed_at - interval %d day, arrived_at=if(arrived_at is null,null,now()- interval %d day),ttn=if(status_id in(%d,%d,%d),'2045%010d',ttn) where id=%d"%(random.randint(0,15) if c in('done','refused') else random.randint(0,5),random.randint(0,12) if c in('done','refused') else 0,random.choice([1,5,2]),S['sent'],S['arrived'],S['taken'],k*7919,o)])
A.j('orders.comment',id=1,text='Клієнт просить подзвонити перед відправкою')
A.j('money.save',type='out',account_id=acc[2],amount=1800,category='Реклама',note='Instagram')
for n,p,t,r in(('Василь','0671239988','Шукає фару на Opel Astra H, ліва','2026-12-16T12:00'),('','0501234545','Килимки в салон Toyota RAV4 2019','2026-12-18T10:00')): A.j('leads.save',name=n,phone=p,text=t,source='OLX',remind_at=r)
