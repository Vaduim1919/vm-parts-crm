. /home/claude/t/lib.sh
mariadb -e "DROP DATABASE IF EXISTS crm; CREATE DATABASE crm"; rm -rf $D/domains; mkdir -p $C; (cd $C && unzip -q /home/claude/out/${OLD:-v1.0.0}.zip); chown -R www-data $D; sleep 3
curl -s --noproxy '*' 127.0.0.1:8090/install.php -d "host=127.0.0.1:3307&name=crm&user=crm&dbpass=crmtest&uname=Вадим Т&login=admin&pass=test-pass-1&code=$CODE" | grep -o 'Встановлено<\|role="alert">[^<]*'
sed -i "s#return array (#return array ( 'np_url'=>'http://127.0.0.1:8091/np','prom_url'=>'http://127.0.0.1:8091/','tg_url'=>'http://127.0.0.1:8091','ro_url'=>'http://127.0.0.1:8091/ro','gh_url'=>'http://127.0.0.1:8091/gh',#" $C/app/config.php
cd /home/claude/t; python3 seed.py; (cd $C && unzip -qo /home/claude/out/vm-parts-crm.zip); chown -R www-data $D; sleep 3
rm -rf /tmp/gh /tmp/n; mkdir -p /tmp/gh/release /tmp/n; cp -r /home/claude/crm/. /tmp/n/; sed -i "s/CRM_VERSION = '1.12.2'/CRM_VERSION = '1.12.3'/" /tmp/n/app/core.php; (cd /tmp/n && zip -qr /tmp/gh/release/vm-parts-crm-1.12.3.zip .)
python3 - <<'E'
import hashlib,json,concurrent.futures as cf,time
h=hashlib.sha256(open('/tmp/gh/release/vm-parts-crm-1.12.3.zip','rb').read()).hexdigest()
json.dump({'version':'1.12.3','zip':'release/vm-parts-crm-1.12.3.zip','sha256':h,'notes':['Тест']},open('/tmp/gh/version.json','w'))
exec(open('/home/claude/t/api_test.py').read().split("A=C('admin'")[0])
A=C('admin','test-pass-1')
with cf.ThreadPoolExecutor(6) as ex: rs=list(ex.map(lambda i:A('settings').status_code,range(6))) # шість одночасних звернень відразу після заміни
ok(rs==[200]*6,'одночасна міграція',rs)
A.j('update.check');u=A.j('settings')['update'];ok(u['new'],'new');ok(A.j('boot')['update']==True,'badge')
M=C('max','manager-1');ok(M('update.apply').status_code==422,'не власник')
r=A.j('update.apply');time.sleep(1);u=A.j('settings')['update'];ok(u['current']=='1.12.3' and u['back']=='1.12.2' and not u['new'],'updated',u);ok(A.j('orders.list')['sum']['n']==34,'дані')
A.j('update.back');time.sleep(1);u=A.j('settings')['update'];ok(u['current']=='1.12.2','rollback',u)
d=json.load(open('/tmp/gh/version.json'));d['sha256']='0'*64;json.dump(d,open('/tmp/gh/version.json','w'));x=A('update.apply');ok(x.status_code==422,'битий архів',x.text)
print('оновлення: пройдено',N[0],'не пройдено',N[1])
E
mariadb crm -N -e "select k,v from settings where k like 'schema%'"; cat $D/domains/vm/vmparts_crm_data/error.log 2>/dev/null | head -c 500
