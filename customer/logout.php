<?php
require_once __DIR__.'/../config/app.php';
unset($_SESSION['user'], $_SESSION['login_success'], $_SESSION['customer_portal'], $_SESSION['supplier_portal']);
session_regenerate_id(true);
redirect('/electrotrack/auth/login.php');
