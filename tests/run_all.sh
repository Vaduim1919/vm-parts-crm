#!/bin/bash
# Усі перевірки: bash run_all.sh [назви]. Кожен набір починає з чистої бази.
cd /home/claude/t; bash pack.sh; bash up.sh; sleep 1; . ./lib.sh; bad=0
for x in ${@:-api np rcv rep st new dup sec ship buy sec2 pay sync race pre flow price}; do
  fresh >/dev/null; case $x in api|sec|ship|buy|sec2|pay|sync|race|pre|flow|price) ;; *) python3 seed.py >/dev/null 2>&1;; esac
  r=$(timeout 90 python3 ${x}_test.py 2>&1 | tail -2); echo "$x: $r"; grep -q "не пройдено 0" <<<"$r" || bad=1
done; exit $bad
