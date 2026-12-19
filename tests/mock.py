import sys;sys.path.insert(0,'/home/claude/t');import np_geo
import json,re
from http.server import *
LOG=[];TR={};ORD=[];RO={'n':130}
DOCS=[]
LIM=[]
CNT=[0]
FILE=[b''];CH=[b'']
NV={};CB={'shift':None,'R':{},'C':{},'mode':'','n':0};import uuid,time
def cbx(s,b=None):
    p=s.path[4:].split('?')[0];m=s.command
    if b is not None: LOG.append([m+' '+p,b])
    if CB['mode']=='down' and not p.startswith('/cashier'): return s.r({},503)
    if p=='/cashier/signinPinCode': return s.r({'access_token':'tk'}) if b.get('pin_code')=='1234' and s.headers.get('X-License-Key')=='lic' else s.r({'message':'Невірний PIN'},403)
    if s.headers.get('Authorization')!='Bearer tk': return s.r({'message':'no auth'},401)
    if p=='/cashier/shift': return s.r(CB['shift'] if CB['shift'] and CB['shift']['status']!='CLOSED' else None)
    if p=='/cash-registers/info': return s.r({'fiscal_number':'TEST777','is_test':True})
    if p=='/shifts': CB['shift']={'id':b['id'],'status':'CREATED','opened_at':time.strftime('%Y-%m-%dT%H:%M:%S+00:00',time.gmtime())};return s.r(CB['shift'],202)
    if p=='/shifts/close': CB['shift']['status']='CLOSED';return s.r(CB['shift'],202)
    if p.startswith('/shifts/'):
        x=dict(CB['shift'] or {});
        if CB['shift']['status']=='CREATED': CB['shift']['status']='OPENED'
        return s.r(x)
    def mk(i,v): CB['n']+=1;CB['R'][i]={'id':i,'status':'CREATED','fiscal_code':None,'sum':v};return CB['R'][i]
    if m=='GET' and p.endswith('/pdf'): d=b'%PDF-1.4 check';s.send_response(200);s.send_header('Content-Length',str(len(d)));s.end_headers();s.wfile.write(d);return
    if m=='GET':
        r=CB['R'].get(p.split('/')[-1])
        if not r: return s.r({'message':'нема'},404)
        if r['status']=='CREATED': r.update(status='DONE',fiscal_code='FN%d'%CB['n'])
        return s.r(r)
    if not CB['shift'] or CB['shift']['status']!='OPENED': return s.r({'message':'Зміну не відкрито','code':'shift.not_opened'},400)
    if CB['mode']=='bad': return s.r({'message':'Касу заблоковано','code':'x'},400)
    pay=sum(x['value'] for x in b.get('payments',[]));tot=round(sum(round(g['good']['price']*g['quantity']/1000) for g in b.get('goods',[]))-sum(d['value'] for d in b.get('discounts',[])))
    if b.get('id') in CB['R']: return s.r({'message':'вже є','code':'receipt.already_exists'},400)
    if p=='/receipts/sell':
        if pay!=tot: return s.r({'message':'Сума оплат не дорівнює сумі чека'},400)
        r=mk(b['id'],pay)
        if CB['mode']=='lost': CB['mode']='';return s.r({},504)
        return s.r(r,201)
    if p=='/prepayment-receipts':
        if pay>=tot: return s.r({'message':'забагато'},400)
        CB['C'][b['custom_relation_id']]=[tot,pay,[b['id']]];return s.r(mk(b['id'],pay),201)
    c=CB['C'].get(p.split('/')[2])
    if not c: return s.r({'message':'ланцюжка немає'},404)
    if p.endswith('/return'): c[0]=-1;return s.r([mk(str(uuid.uuid4()),c[1])],201)
    if c[1]+pay>c[0]: return s.r({'message':'already paid','code':'prepayment.already_paid'},400)
    c[1]+=pay;return s.r(mk(b['id'],pay),201)
def nvp(s,raw):
    import base64,subprocess
    open('/tmp/nv.b','wb').write(raw);open('/tmp/nv.s','wb').write(base64.b64decode(s.headers.get('x-sign','')))
    if subprocess.run(['openssl','dgst','-sha256','-verify','/tmp/nv.pub','-signature','/tmp/nv.s','/tmp/nv.b'],capture_output=True).returncode: return s.r({'error':'bad sign'},401)
    b=json.loads(raw);p=s.path[6:];LOG.append(['NV '+p,b])
    if b['merchant_id']!='2': return s.r({'error':'merchant'},403)
    if p=='/session': i=str(uuid.uuid4());NV[i]={'id':i,'status':'created','amount':'0'};return s.r({'id':i,'metadata':b.get('metadata')})
    x=NV.get(b['session_id'])
    if not x: return s.r({'error':'SessionNotFoundError'},404)
    if p=='/payment': x['amount']='%.2f'%b['amount'];return s.r({'id':x['id'],'url':'http://127.0.0.1:8091/payhere/'+x['id']})
    if p=='/get-status': return s.r(x)
    if p=='/expire':
        if x['status'] not in('created','failed'): return s.r({'error':'cannot'},400)
        x['status']='expired';return s.r(None)
    if p=='/void': x['status']='voided';return s.r(None)
class H(BaseHTTPRequestHandler):
    def log_message(s,*a):pass
    def r(s,o,c=200):
        b=json.dumps(o).encode();s.send_response(c);s.send_header('Content-Type','application/json');s.send_header('Content-Length',str(len(b)));s.end_headers();s.wfile.write(b)
    def do_GET(s):
        if s.path=='/_log': return s.r(LOG)
        if s.path=='/_nv': return s.r(NV)
        if s.path=='/_cb': return s.r(CB)
        if s.path.startswith('/cbx/'): return cbx(s)
        if s.path=='/_file': s.send_response(200);s.send_header('Content-Length',str(len(FILE[0])));s.end_headers();s.wfile.write(FILE[0]);return
        if s.path=='/_chat': return s.r({'t':CH[0].decode('utf-8','ignore')})
        if 'orders/list' in s.path:
            if 'badtoken' in s.headers.get('Authorization',''): return s.r({'error':'x'},401)
            return s.r({'orders':ORD})
        if s.path.startswith('/ro/'):
            import urllib.parse as U,os
            u=U.urlparse(s.path);p=u.path[3:];q=U.parse_qs(u.query);pg=int(q.get('page',['1'])[0])
            if s.headers.get('Authorization')!='Bearer rokey': return s.r({'message':'Invalid token'},401)
            N=RO['n']
            if p=='/company': return s.r({'data':{'id':1},'success':True})
            if p=='/company/employees': return s.r({'data':[{'id':1,'first_name':'Іван','last_name':'Коваль'},{'id':2,'first_name':'Максим','last_name':'Бондар'}]})
            if p=='/orders/statuses': return s.r({'data':[{'id':10+i,'name':x} for i,x in enumerate(['Нове','Передано в доставку','Закрито','Відмова'])]})
            if p=='/finance/cashflow-categories': return s.r({'data':[{'id':5,'title':'Реклама','direction':'expense'}]})
            if p=='/finance/accounts': return s.r({'data':[{'id':71,'title':'Безготівкова','payment_method':'cashless','balance':'%.2f'%(sum(100+i for i in range(1,N+1) if i%3==0)-500)},{'id':72,'title':'Готівкова','payment_method':'cash','balance':'0.00'}]})
            if p=='/contacts/organizations': return s.r({'data':[{'id':900,'name':'BEG AUTO','supplier':True,'phones':[{'phone':'+380670001122'}]}],'count':1})
            if p=='/inquiries': return s.r({'data':[{'id':1,'client_name':'Петро','client_phone':'+380501112233','comment':'фара','status':{'id':1,'name':'Дорого'},'created_at':'2026-10-01T10:00:00Z'}],'count':1})
            if p=='/sales': return s.r({'message':'forbidden'},403) 
            def page(n,f): return s.r({'data':[f(i) for i in range((pg-1)*50+1,min(pg*50,n)+1)],'page':pg,'count':n,'success':True})
            if p=='/contacts/people': return page(N,lambda i:{'id':5000+i,'first_name':'Клієнт%d'%i,'last_name':'Прізвище','phones':[{'title':'м','phone':'+3809700%05d'%i}],'address':'Харків, Відділення 5','supplier':False,'created_at':'2026-01-05T10:00:00Z'})
            if p=='/orders': return page(N,lambda i:{'id':8000+i,'number':'A%d'%i,'created_at':'2026-11-%02dT10:00:00Z'%(i%28+1),'closed_at':'2026-11-29T10:00:00Z' if i%3==0 else None,'status':{'id':12 if i%3==0 else 11 if i%3==1 else 13,'name':'Закрито' if i%3==0 else 'Передано в доставку' if i%3==1 else 'Відмова'},'client':{'id':5000+i},'manager_id':1+i%2,'ad_campaign':{'id':1,'name':'PROM'},'manager_notes':'нотатка' if i%5==0 else '','malfunction':''})
            m=re.match(r'/orders/(\d+)/items',p)
            if m:
                i=int(m[1])-8000;return s.r([{'id':1,'quantity':'2.000','price':'%d.00'%(60+i),'cost':'40.00000','entity':{'id':3,'type':'product','sku':'VLOD-F101 WH/D.GY M','title':'Чохол'},'discount':{'type':'value','percentage':0,'amount':'20.00'}}])
            m=re.match(r'/finance/accounts/(\d+)/transactions',p)
            if m and m[1]=='71':
                L=[i for i in range(1,N+1) if i%3==0]
                return page(len(L)+1,lambda k:{'id':k,'amount':'%d.00'%(100+L[k-1]),'direction':'income','created_at':'2026-11-29T10:00:00Z','client':{'id':5000+L[k-1]},'related_document':{'id':8000+L[k-1],'type':'order'},'category':{'id':1,'title':'Оплата'}} if k<=len(L) else {'id':99999,'amount':'500.00','direction':'expense','created_at':'2026-11-29T10:00:00Z','category':{'id':5,'title':'Реклама'},'description':'fb'})
            return s.r({'data':[],'count':0})
        if '/type/pdf/' in s.path:
            LOG.append([s.path,{}]);b=b'%PDF-1.4 test';s.send_response(200);s.send_header('Content-Length',str(len(b)));s.end_headers();s.wfile.write(b);return
        if s.path.startswith('/gh/'):
            import os
            f='/tmp/gh'+s.path.split('?')[0][3:].split('/main',1)[1]
            if not os.path.isfile(f): return s.r({},404)
            b=open(f,'rb').read();s.send_response(200);s.send_header('Content-Length',str(len(b)));s.end_headers();s.wfile.write(b);return
        if 'getUpdates' in s.path: return s.r({'ok':True,'result':[{'message':{'chat':{'id':77,'first_name':'Вадим'}}}]})
    def do_POST(s):
        raw=s.rfile.read(int(s.headers['Content-Length']))
        if s.path.endswith('/sendDocument'):
            i=raw.find(b'PK\x03\x04');FILE[:]=[raw[i:raw.rfind(b'\r\n--')]];CH[:]=[raw[:i]];return s.r({'ok':True})
        if s.path.startswith('/nv/v1/'): return nvp(s,raw)
        b=json.loads(raw or '{}')
        if s.path.startswith('/cbx/'): return cbx(s,b)
        if s.path=='/_nv': NV[b['id']].update(b); return s.r({})
        if s.path=='/_cb':
            if 'old' in b: CB['shift']['opened_at']='2026-12-01T08:00:00+00:00'
            else: CB.update(b)
            return s.r({})
        if s.path=='/_lim': LIM[:]=[1]*b['n']; return s.r({})
        if s.path=='/_docs': DOCS[:]=b; return s.r({})
        if s.path=='/_tr': TR.update(b); return s.r({})
        if s.path=='/_cnt': CNT[0]=0; return s.r({})
        if s.path=='/_ord': ORD[:]=b; return s.r({})
        LOG.append([s.path,b])
        if 'sendMessage' in s.path or 'orders/set_status' in s.path or 'save_declaration' in s.path: return s.r({'ok':True,'status':'success'})
        m=b['calledMethod'];p=b['methodProperties'];d=[]
        if b['apiKey']!='npkey': return s.r({'success':False,'errors':['API key is wrong'],'data':[]})
        if m=='searchSettlements': d=[{'Addresses':[{'Present':'м. Вінниця, Вінницька обл.','DeliveryCity':'city-vn'},{'Present':'м. Харків','DeliveryCity':'city-kh'}]}]
        if m=='searchSettlements' and p['CityName']!='Вінниця' and p.get('Limit')=='50': d=[{'Addresses':np_geo.cities(p['CityName'])}]
        if m=='getWarehouses' and p.get('Limit') in('1','200'): d=np_geo.whs(p)
        elif m=='getWarehouses': d=[{'Ref':'wh1','Description':'Відділення №1: вул. Тестова, 1','CategoryOfWarehouse':'Branch'},{'Ref':'pm1','Description':'Поштомат №26701','CategoryOfWarehouse':'Postomat'}]
        if m=='getCounterparties': d=[{'Ref':'snd','Description':'Приватна особа'}]
        if m=='getCounterpartyContactPersons': d=[{'Ref':'cnt','Phones':'380631112233','Description':'Тест Тестович'}]
        if b['modelName']=='Counterparty' and m=='save': d=[{'Ref':'rcp','ContactPerson':{'data':[{'Ref':'rcpc'}]}}]
        if b['modelName']=='InternetDocument' and m=='save' and p['RecipientsPhone'].endswith('0000'): return s.r({'success':False,'data':[],'errors':['Телефон отримувача невірний']})
        if b['modelName']=='InternetDocument' and m=='save': CNT[0]+=1;d=[{'Ref':'ttnref' if CNT[0]<2 else 'ttnref%d'%CNT[0],'CostOnSite':85,'IntDocNumber':'204510000%05d'%CNT[0],'EstimatedDeliveryDate':'20.12.2026'}]
        if m=='getDocumentList' and LIM:
            LIM.pop(); return s.r({'success':False,'data':[],'errors':['To many requests']})
        if m=='getDocumentList': d=DOCS if (p['Page']=='1' and p['DateTimeFrom'].endswith('12.2026')) else []
        if m=='insertDocuments': d=[{'Ref':'reg-ref-1','Number':'105-00012345','Errors':[],'Warnings':[]}]
        if m=='delete': d=[{'Ref':'ttnref'}]
        if m=='getStatusDocuments': d=[(lambda v:{'Number':x['DocumentNumber'],'StatusCode':str(v if not isinstance(v,dict) else v['StatusCode']),'Status':'Статус','ActualDeliveryDate':'2026-12-10 10:00:00',**(v if isinstance(v,dict) else {})})(TR.get(x['DocumentNumber'],1)) for x in p['Documents']]
        s.r({'success':True,'data':d,'errors':[]})
ThreadingHTTPServer(('127.0.0.1',8091),H).serve_forever()
