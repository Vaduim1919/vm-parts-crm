#!/bin/bash
# Готує порожню Linux-машину: Apache на 127.0.0.1:8090, MariaDB на 3307, підставні Prom / Нова Пошта / Telegram / GitHub на 8091.
# Запуск із клона репозиторію: bash tests/setup.sh, потім bash /home/claude/t/run_all.sh
set -e; S=$(cd "$(dirname "$0")/.." && pwd); H=/home/claude; mkdir -p $H/crm $H/t $H/out $H/test
(cd "$S" && cp -a api.php cron.php index.php install.php p.php print.php robots.txt .htaccess app assets storage $H/crm/); cp -a "$S"/tests/. $H/t/
command -v mariadbd >/dev/null || (apt-get update -q && apt-get install -yq mariadb-server)
command -v apache2 >/dev/null || (apt-get update -q && apt-get install -yq apache2 libapache2-mod-php php-mysql php-mbstring php-curl php-zip php-xml)
python3 -c 'import requests, pyzipper' 2>/dev/null || pip install -q --break-system-packages requests pyzipper
a2enmod -q rewrite headers; cat > /etc/apache2/sites-enabled/crm-test.conf <<'C'
Listen 127.0.0.1:8090
<VirtualHost *:8090>
DocumentRoot /home/claude/test/domains/vm/public_html/crm
<Directory /home/claude/test>
AllowOverride All
Require all granted
</Directory>
</VirtualHost>
C
bash $H/t/up.sh; sleep 2
mariadb -e "CREATE DATABASE IF NOT EXISTS crm; CREATE USER IF NOT EXISTS crm@'127.0.0.1' IDENTIFIED BY 'crmtest'; GRANT ALL ON crm.* TO crm@'127.0.0.1'"
echo готово
