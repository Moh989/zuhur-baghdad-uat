<?php
require_once __DIR__ . '/../../core/bootstrap.php';
redirect('modules/payments/print_receipt.php?id=' . (int) ($_GET['id'] ?? 0) . '&autoprint=1');
