<?php
foreach (['core', 'secure', 'migrate', 'orders', 'catalog', 'money', 'net', 'ship', 'novapay', 'fiscal', 'prices', 'import', 'xls', 'ro', 'update', 'tasks', 'stock', 'reports'] as $f) require_once __DIR__ . "/$f.php";
if (!cfg()) { if (PHP_SAPI === 'cli') exit("Спершу відкрийте install.php у браузері\n"); header('Location: install.php'); exit; }
if ((int)Set::get('schema', 0) < SCHEMA) migrate(); // після оновлення файлів
