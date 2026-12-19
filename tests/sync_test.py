exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
import subprocess,tempfile
sql=lambda q:subprocess.run(['mariadb','crm','-Ne',q],capture_output=True,text=True).stdout.strip()
def php(code):
    open('/tmp/b.php','w').write("<?php require '/home/claude/test/domains/vm/public_html/crm/app/boot.php'; "+code); r=subprocess.run(['php','/tmp/b.php'],capture_output=True,text=True);return (r.stdout+r.stderr)[:900]
A=C('admin','test-pass-1')
# Prom: одне погане замовлення посеред списку та друга сторінка
import http.server,threading,json as J,urllib.parse as up
Q=[]
def po(i,**k): return dict(id=i,status='pending',date_created='2026-12-19T09:%02d:00'%(i%60),client_first_name='Т',client_last_name=str(i),phone='+38066%07d'%i,products=[dict(sku='',name='Товар',quantity=1,price='10 грн')],delivery_option=dict(name='Нова Пошта'),payment_option=dict(name='Накладений'),delivery_address='',**{})|k
D={'L':[]}
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(s):
        q=up.parse_qs(up.urlparse(s.path).query);Q.append(s.path);L=sorted(D['L'],key=lambda o:-o['id'])
        if 'last_id' in q: L=[o for o in L if o['id']<int(q['last_id'][0])]
        b=J.dumps({'orders':L[:int(q.get('limit',['20'])[0])]}).encode();s.send_response(200);s.send_header('Content-Length',str(len(b)));s.end_headers();s.wfile.write(b)
    def log_message(s,*a): pass
threading.Thread(target=http.server.HTTPServer(('127.0.0.1',8099),H).serve_forever,daemon=True).start()
run="$GLOBALS['x']=1; Set::put('prom',[['id'=>'9','name'=>'P','token'=>'t','on'=>true]]); Prom::$url='http://127.0.0.1:8099/';"
cfgf='/home/claude/test/domains/vm/public_html/crm/app/config.php';c=open(cfgf).read();import re;open(cfgf,'w').write(re.sub(r"'prom_url'=>'[^']*'","'prom_url'=>'http://127.0.0.1:8099/'",c))
n=lambda:int(sql("select count(*) from orders where ext_cab='9'"))
S=lambda:php(run+"print_r(Prom::sync());")
for name,bad in(('без товарів',dict(products=[])),('без клієнта',dict(phone='',client_first_name='',client_last_name=''))):
    sql("delete from orders where ext_cab='9'");D['L']=[po(1),po(2)|bad,po(3)];o=S();ok(n()==2 and 'Prom №2' in o,name,(n(),o))
sql("delete from orders where ext_cab='9'");D['L']=[po(i) for i in range(1,251)];S();ok(n()==250,'250 замовлень',n());S();ok(n()==250,'без дублів')
acc=A.j('boot')['accounts'][0]['id'];A.j('settings.save',np_acc=str(acc),np_pay='taken',np_key='npkey');bal=lambda:[a['balance'] for a in A.j('boot')['accounts'] if a['id']==acc][0]
sent=int(sql("select id from statuses where code='sent'"))
def two(t,st,**v):
    L=[]
    for k in(1,2):
        i=A.j('orders.save',client=dict(name='К',phone='0661234567'),items=[dict(name='x',qty=1,price=100*k,cost=1)],ship='np',ship_city='Х',ship_wh='1',pay='cod',ttn=t)['id'];A.j('orders.status',id=i,status_id=sent);L.append(i)
    b=bal();R.post(M+'_tr',json={t:dict(StatusCode=st,**v)});A.j('np.track');A.j('np.track');return round(bal()-b,2),[float(A.j('orders.get',id=i)['paid']) for i in L],[sql(f'select s.code from orders o join statuses s on s.id=o.status_id where o.id={i}') for i in L]
r=two('20450000000701',7);ok(r[2]==['arrived']*2,'прибули обидва',r)
r=two('20450000000702',9,RedeliverySum=300);ok(r[0]==300 and r[1]==[100,200] and r[2]==['done']*2,'переказ на двох',r)
r=two('20450000000703',9,RedeliverySum=150);ok(r[0]==150 and sum(r[1])==150,'не більше за переказ',r)
print('синхронізація: пройдено',N[0],'не пройдено',N[1])
