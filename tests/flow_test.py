exec(open('/home/claude/t/sync_test.py').read().split("S=lambda:php")[0])
ok=globals()['ok'];S=lambda:php(run+"print_r(Prom::sync());")
DET={};OUT=[]
def g(s):
    p=up.urlparse(s.path).path;m=re.match(r'.*/orders/(\d+)$',p)
    if m: b=J.dumps({'order':{'id':int(m[1]),'delivery_provider_data':{'declaration_number':DET.get(int(m[1]))}}}).encode()
    else:
        L=sorted(D['L'],key=lambda o:-o['id']);b=J.dumps({'orders':L}).encode()
    s.send_response(200);s.send_header('Content-Length',str(len(b)));s.end_headers();s.wfile.write(b)
def po_(s):
    OUT.append((s.path,J.loads(s.rfile.read(int(s.headers['Content-Length'])))));b=b'{"status":"success"}';s.send_response(200);s.send_header('Content-Length',str(len(b)));s.end_headers();s.wfile.write(b)
H.do_GET=g;H.do_POST=po_
code=lambda i:sql(f'select s.code from orders o join statuses s on s.id=o.status_id where o.id={i}');G=lambda i:A.j('orders.get',id=i)
A.j('settings.save',prom_ttn='1',np_key='npkey');D['L']=[po(i) for i in(1,2,3,4)];S();oid=lambda e:int(sql(f"select id from orders where ext_cab='9' and ext_id='{e}'"));a,b,c,d=map(oid,(1,2,3,4))
def ttn(i,t): o=G(i);A.j('orders.save',id=i,client=o['client'],items=o['items'],ship='np',ttn=t)
ttn(a,'20450000000901');ok(len(OUT)==1 and OUT[0][1]['declaration_id']=='20450000000901' and OUT[0][1]['order_id']==1,'ручна ТТН → Prom',OUT)
o=G(a);A.j('orders.save',id=a,client=o['client'],items=o['items'],ship='np',ttn='20450000000901',note='x');ok(len(OUT)==1,'без повтору');DET[2]='20450000000902';ttn(b,'20450000000902');ok(len(OUT)==1,'на Prom уже є')
D['L']=[po(3,delivery_provider_data=dict(declaration_number='20450000000903')),po(4,delivery_provider_data=dict(declaration_number='20450000000901'))];S();ok(G(c)['ttn']=='20450000000903','ТТН з Prom');ok(G(d)['ttn']=='','чужа ТТН не береться')
A.j('orders.status',id=c,status_id=int(sql("select id from statuses where code='buy'")));R.post(M+'_tr',json={'20450000000903':dict(StatusCode=1),'20450000000901':dict(StatusCode=5)});A.j('np.track');ok(code(c)=='buy' and code(a)=='sent','відстеження з «Закупити»/«Нові»',(code(c),code(a)));R.post(M+'_tr',json={'20450000000903':dict(StatusCode=5)});A.j('np.track');ok(code(c)=='sent','поїхало саме')
# прихід наперед
def rec(i,**k): it=G(i)['items'][0];A.j('purchase.receive',supplier_id=None,lines=[dict(item_id=it['id'],product_id=it['product_id'],name=it['name'],qty=it['qty'],price=5)],**k)
def mk(): return A.j('orders.save',client=dict(name='К',phone='0661234500'),items=[dict(name='Т%d'%mk.n,qty=1,price=10,cost=1)],ship='np',pay='cod')['id']
mk.n=1;i=mk();rec(i,hold=1);ok(code(i)=='buy' and G(i)['items'][0]['buy']=='got','прихід наперед',code(i));A.j('orders.next',id=i,**{'from':'buy'});ok(code(i)=='pack','приїхало');mk.n=2;i=mk();rec(i);ok(code(i)=='pack','звичайний прихід')
t=php("require_once '/home/claude/test/domains/vm/public_html/crm/app/boot.php'; TG::daily(); echo 'ok';");ok(t.strip()=='ok','зведення',t)
print('робочий день: пройдено',N[0],'не пройдено',N[1])
