D=/home/claude/test; C=$D/domains/vm/public_html/crm
CODE=$(grep -o "'[A-Z0-9]*'" /home/claude/out/crm/app/install-code.php | tr -d "'")
fresh(){ mariadb -e "DROP DATABASE IF EXISTS crm; CREATE DATABASE crm"; rm -rf $D/domains; mkdir -p $C; (cd $C && unzip -q /home/claude/out/vm-parts-crm.zip); chown -R www-data $D; sleep 3
curl -s --noproxy '*' 127.0.0.1:8090/install.php -d "host=127.0.0.1:3307&name=crm&user=crm&dbpass=crmtest&uname=Вадим Т&login=admin&pass=test-pass-1&code=$CODE" | grep -o 'Встановлено<\|role="alert">[^<]*'
python3 - <<P
p='$C/app/config.php';t=open(p).read();open(p,'w').write(t.replace("return array (","return array ( 'nv_url'=>'http://127.0.0.1:8091/nv','cb_url'=>'http://127.0.0.1:8091/cbx','np_pdf'=>'http://127.0.0.1:8091','np_url'=>'http://127.0.0.1:8091/np','prom_url'=>'http://127.0.0.1:8091/','tg_url'=>'http://127.0.0.1:8091','ro_url'=>'http://127.0.0.1:8091/ro','gh_url'=>'http://127.0.0.1:8091/gh',",1))
P
}
