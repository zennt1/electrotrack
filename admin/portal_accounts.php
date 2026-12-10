<?php
require_once __DIR__.'/../config/app.php';
require_role(['admin']);
flash('Customer accounts are now included in User management.','info');
redirect('/electrotrack/admin/users.php');
