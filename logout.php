<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
if (current_user()) {
    log_activity('logout');
}
logout_user();
header('Location: login.php');
