cd /home/claude/out; IC=/home/claude/out/ic.php; [ -f $IC ] || echo "<?php return 'TESTCODE';" > $IC
rm -rf crm; mkdir crm; cp -r /home/claude/crm/. crm/; cp $IC crm/app/install-code.php; rm -f vm-parts-crm.zip; (cd crm && zip -qr ../vm-parts-crm.zip .)
