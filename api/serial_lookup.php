<?php
require_once __DIR__.'/../config/database.php';require_once __DIR__.'/../config/app.php';require_login();
header('Content-Type: application/json; charset=utf-8');
$sn=trim($_GET['serial']??'');if($sn===''){http_response_code(400);echo json_encode(['error'=>'Serial number is required']);exit;}
$s=$pdo->prepare("SELECT s.serial_number,s.status,p.product_name,p.brand,p.model FROM serial_numbers s JOIN products p ON p.product_id=s.product_id WHERE s.serial_number=? LIMIT 1");$s->execute([$sn]);$r=$s->fetch();
if(!$r){http_response_code(404);echo json_encode(['error'=>'No matching serial number found']);exit;}echo json_encode($r);
