pgrep mariadbd >/dev/null || { mkdir -p /run/mysqld; chown mysql /run/mysqld; (setsid mariadbd --user=mysql --bind-address=127.0.0.1 --port=3307 >/tmp/db.log 2>&1 &); sleep 4; }
pgrep apache2 >/dev/null || { mkdir -p /home/claude/test; apachectl start 2>&1 | grep -v AH00558; }
pkill -f mock.py; (setsid python3 /home/claude/t/mock.py >/tmp/mock.log 2>&1 &); sleep 1
