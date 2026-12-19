# Що бачить працівник без прав і стороння людина за посиланням; зіпсовані файли; робота під час автоматичних завдань
exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import threading,re,io,zipfile,glob,time
A=C('admin','test-pass-1');sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],check=True,capture_output=True,text=True).stdout.strip()
A.j('users.save',name='Без Прав',login='zero',**{'pass':'kavun-traktor-77'},role='manager',perms=[],active=1);W=C('zero','kavun-traktor-77');ok(W.ok and W('boot').status_code==200,'вхід')
oid=int(sql('select order_id from money where order_id is not null limit 1'));cid=int(sql(f'select client_id from orders where id={oid}'));sid=int(sql('select id from contacts where is_supplier=1 limit 1'));pid=int(sql('select product_id from order_items where cost>0 limit 1'));rid=int(sql('select id from receipts limit 1'))
src=open('/home/claude/crm/api.php').read();acts=[a for a in re.findall(r"'([a-z]+(?:\.[a-z]+)?)' => (?:fn|function|\$P)",src) if a.split('.')[-1] in('list','get','suggest','board','find','needs','ledger','match','page','log','before','settings','sec','reports','debts','recon','payroll','flow','returns','stock','audit','boot','summary','senders','test') or '.' not in a and a not in('logout','label','registry','file','check','export')]
BAD={'cost','profit','balance','debt0','spent_profit','markup','pass','totp','recovery','np_key','token'}
def walk(x,p=''):
    if isinstance(x,dict):
        for k,v in x.items():
            if k in BAD and not p.endswith('.perms') and v not in(None,'',0,'0','0.00',False,[]) : yield p+'.'+k
            yield from walk(v,p+'.'+k)
    elif isinstance(x,list):
        for v in x[:30]: yield from walk(v,p+'[]')
seen=0
for a in sorted(set(acts)):
    for d in (dict(id=oid),dict(id=cid),dict(id=sid,supplier=1),dict(id=pid),dict(id=rid),dict(q='а',supplier=1),dict(sort='profit'),dict(skus=['745336','VLOD-F101'],bal='we',supplier=1)):
        r=W(a,**d);seen+=r.status_code==200
        if r.status_code>=500: ok(False,'збій для працівника',(a,d,r.text[:80]))
        elif r.status_code==200 and 'json' in r.headers.get('Content-Type',''):
            z=sorted(set(walk(r.json())));ok(not z,'працівник бачить зайве: '+a,(d,z[:5]))
print('дій для читання',len(set(acts)),'відкритих відповідей',seen)
# відсортувати за прибутком = дізнатись порядок; фільтр за прибутком/боргом
for a,d in (('orders.list',dict(sort='profit')),('products.list',dict(sort='cost')),('contacts.list',dict(supplier=1,sort='debt'))): x=W(a,**d).json()['rows'];y=W(a,**{k:v for k,v in d.items() if k!='sort'}).json()['rows'];ok([i['id'] for i in x]==[i['id'] for i in y],'порядок видає приховане: '+a)
# сторінка клієнта
k=A.j('orders.link',id=oid)['k'];h=R.get(U+'p.php?k='+k).text;ok(not re.search(r'собіварт|закуп|прибуток|profit|"cost"',h,re.I),'посилання клієнта видає зайве')
g=A.j('orders.get',id=oid);A.j('orders.save',id=oid,client=g['client'],items=g['items'],note='ТАЄМНА-ПРИМІТКА');ok('ТАЄМНА' not in R.get(U+'p.php?k='+k).text,'внутрішня примітка видна клієнту')
ok(R.get(U+'p.php?k='+k[:-1]+'x').status_code in(403,404),'чуже посилання')
for t in ('warranty','invoice','order'): r=R.get(U+f'print.php?t={t}&id={oid}',allow_redirects=False);ok(r.status_code in(401,403,302,404),'друк без входу',r.status_code)
# зіпсовані файли
b=io.BytesIO();z=zipfile.ZipFile(b,'w');z.writestr('xl/worksheets/sheet1.xml','<a');z.close()
for n,c in (('a.xlsx',b.getvalue()),('b.xlsx',b'PK\x03\x04garbage'),('c.xls',b'\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1'+b'\0'*600),('d.csv',b''),('e.csv',b'\xff\xfe\x00;\n'*50),('f.xml',b'<!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><yml_catalog><shop><offers><offer><name>&a;</name><vendorCode>Q1</vendorCode><price>1</price></offer></offers></shop></yml_catalog>')):
    for a,d in (('import.upload',dict(kind='products')),('prices.upload',{}),('ro.file',{}),('files.upload',dict(id=oid)),('logo.upload',{})):
        s=A.s;r=s.post(U+'api.php?a='+a,data={k:str(v) for k,v in d.items()},files={'file':(n,c)});ok(r.status_code in(200,422,400) and 'root:' not in r.text,'файл '+n+' → '+a,(r.status_code,r.text[:120]))
        if r.status_code==400: ok(False,'файл дав технічну помилку '+n+' '+a,r.text[:100])
# cron разом із роботою
A.j('settings.save',np_key='k'*32);D=[os.path.dirname(x) for x in glob.glob('/home/claude/test/**/cron.php',recursive=True)][0]
E_=[]
def cr():
    for _ in range(4): E_.append(subprocess.run(['su','-s','/bin/sh','www-data','-c',f'php {D}/cron.php'],capture_output=True,text=True));sql("delete from settings where k like 'job_%'")
def us():
    for i in sql('select id from orders order by id desc limit 25').split(): A('orders.next',id=int(i));A('np.track',id=int(i));A('orders.pay',id=int(i),amount=10,account_id=1)
T=[threading.Thread(target=cr),threading.Thread(target=cr),threading.Thread(target=us),threading.Thread(target=us)];[t.start() for t in T];[t.join() for t in T];ok(not any(e.stdout or e.stderr for e in E_),'cron мовчить',[e.stdout+e.stderr for e in E_ if e.stdout or e.stderr][:2])
B_=[os.path.dirname(x) for x in glob.glob('/home/claude/test/**/crm-*.sql.gz',recursive=True)][0];sql("delete from settings where k like 'job_%'");subprocess.run(['chmod','000',B_]);cr_=lambda:subprocess.run(['su','-s','/bin/sh','www-data','-c',f'php {D}/cron.php'],capture_output=True);cr_()
k=sql('''select k,unix_timestamp()-cast(replace(v,'"','') as unsigned) from settings where k like 'job_backup%' ''').split('\t');subprocess.run(['chmod','750',B_]);ok(time.localtime().tm_hour<3 or 86400*2-float(k[1])<1900,'невдала нічна копія повториться за пів години',k)
for x in A.j('reports.audit')['checks'][:]:
    if x['title'] in('Залишок не дорівнює руху товару','Оплати замовлення не дорівнюють касі','Сума замовлення не дорівнює товарам'): ok(x['n']==0,x['title'],x['rows'][:3])
for f in glob.glob('/home/claude/test/**/error.log',recursive=True): print(''.join(l[:260]+'\n' for l in open(f).read().split('\n') if re.match(r'^20\d\d',l))[:2500])
print('витоки: пройдено',N[0],'не пройдено',N[1])
